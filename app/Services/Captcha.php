<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * The captcha on the sign-in, registration and password reset forms. An admin
 * picks the provider: ALTCHA (self-hosted), Cloudflare Turnstile or Google
 * reCAPTCHA v2 ("I'm not a robot"). Off by default.
 */
class Captcha
{
    public const SETTING_PROVIDER = 'captcha_provider';
    public const SETTING_BLOCK_APP = 'captcha_block_app';

    public const NONE = 'none';
    public const ALTCHA = 'altcha';
    public const PROVIDERS = [self::NONE, self::ALTCHA, 'turnstile', 'recaptcha'];

    /** Providers that check the answer on their own servers, with a key pair. */
    public const EXTERNAL = [
        'turnstile' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
        'recaptcha' => 'https://www.google.com/recaptcha/api/siteverify',
    ];

    private const MAX_TOKEN_LENGTH = 4096;

    public function __construct(private SettingsService $settings, private Altcha $altcha)
    {
    }

    public function provider(): string
    {
        $provider = $this->settings->get(self::SETTING_PROVIDER);

        return in_array($provider, self::PROVIDERS, true) ? $provider : self::NONE;
    }

    public function isEnabled(): bool
    {
        return $this->provider() !== self::NONE;
    }

    /** Whether the mobile app, which can't show a captcha, is turned away. */
    public function blocksApp(): bool
    {
        return $this->isEnabled() && $this->settings->get(self::SETTING_BLOCK_APP) === true;
    }

    /**
     * Check what the widget produced. An external provider that can't be
     * reached counts as a failed check.
     */
    public function verify(mixed $token): bool
    {
        if (!is_string($token) || $token === '' || strlen($token) > self::MAX_TOKEN_LENGTH) {
            return false;
        }

        $provider = $this->provider();

        if ($provider === self::ALTCHA) {
            return $this->altcha->verify($token);
        }

        try {
            $response = Http::asForm()->timeout(10)->post(self::EXTERNAL[$provider], [
                'secret' => (string) Setting::where('key', "{$provider}_secret_key")->value('value'),
                'response' => $token,
            ]);

            return $response->ok() && $response->json('success') === true;
        } catch (\Throwable $e) {
            Log::warning("Captcha check with {$provider} failed: " . $e->getMessage());

            return false;
        }
    }

    /**
     * Why these settings changes can't be saved, or null. An external provider
     * without both its keys would lock everyone out.
     *
     * @param  array<string, ?string>  $changes  settings being saved
     * @param  list<string>  $cleared  secrets being removed
     * @return array{key: string, error: string}|null
     */
    public static function invalidChange(array $changes, array $cleared): ?array
    {
        $touched = array_filter(
            array_keys($changes),
            fn ($key) => $key === self::SETTING_PROVIDER || preg_match('/^(turnstile|recaptcha)_/', $key)
        );
        if ($touched === []) {
            return null;
        }

        $stored = fn (string $key) => (string) Setting::where('key', $key)->value('value');

        $provider = array_key_exists(self::SETTING_PROVIDER, $changes)
            ? $changes[self::SETTING_PROVIDER]
            : ($stored(self::SETTING_PROVIDER) ?: self::NONE);

        if (!in_array($provider, self::PROVIDERS, true)) {
            return [
                'key' => self::SETTING_PROVIDER,
                'error' => 'Captcha provider must be one of: ' . implode(', ', self::PROVIDERS),
            ];
        }

        if (!isset(self::EXTERNAL[$provider])) {
            return null;
        }

        $siteKey = "{$provider}_site_key";
        $site = array_key_exists($siteKey, $changes) ? (string) $changes[$siteKey] : $stored($siteKey);
        if (trim($site) === '') {
            return ['key' => $siteKey, 'error' => 'This captcha provider needs a site key'];
        }

        $secretKey = "{$provider}_secret_key";
        $typed = (string) ($changes[$secretKey] ?? '');
        if (in_array($secretKey, $cleared, true) || ($typed === '' && $stored($secretKey) === '')) {
            return ['key' => $secretKey, 'error' => 'This captcha provider needs a secret key'];
        }

        return null;
    }
}
