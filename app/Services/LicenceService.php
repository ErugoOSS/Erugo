<?php

namespace App\Services;

use App\Models\Setting;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * The Pro app licence.
 *
 * The mobile app reads a signed licence string from /api/app/v1/config (the
 * "licence" setting). Licences can't be taken back once issued, so erugo.app
 * issues short ones and this server fetches a fresh one by itself, using a
 * licence key the admin pastes into the settings. The key is a secret: it is
 * stored encrypted and never sent to anyone but erugo.app.
 *
 * An admin can still paste a licence string instead of a key. That one is
 * served as it is and never refreshed.
 */
class LicenceService
{
    public const KEY_PATTERN = '/^erugo_lk_[A-Za-z0-9_-]{43}$/';

    // erugo.app answers with one of these when the licence should stop being
    // served. Any other failure leaves the stored licence alone.
    private const REFUSALS = ['invalid_key', 'revoked', 'lapsed'];

    private const DAY = 86400;
    private const HOUR = 3600;

    public function __construct(private SettingsService $settings) {}

    public static function looksLikeKey(?string $value): bool
    {
        return preg_match(self::KEY_PATTERN, trim((string) $value)) === 1;
    }

    /**
     * Save what the admin pasted: a licence key, a licence string, or nothing
     * to remove the licence. A key is tried against erugo.app straight away so
     * the admin can see whether it works.
     */
    public function submit(?string $value): void
    {
        $value = trim((string) $value);

        if ($value === '') {
            $this->write('licence_key', '');
            $this->write('licence', '');
            $this->writeState([]);
            return;
        }

        if (self::looksLikeKey($value)) {
            $this->write('licence_key', Crypt::encryptString($value));
            $this->refresh();
            return;
        }

        // The settings screen sends the stored licence back with every save.
        if ($value === (string) $this->read('licence')) {
            return;
        }

        $this->write('licence_key', '');
        $this->write('licence', $value);
        $this->writeState([]);
    }

    public function hasKey(): bool
    {
        return $this->key() !== null;
    }

    /**
     * Called by the hourly job. Does nothing until the next fetch is due.
     */
    public function refreshIfDue(): void
    {
        if (!$this->hasKey()) {
            return;
        }

        $next = $this->state()['next_check_at'] ?? null;
        if ($next && Carbon::parse($next)->isFuture()) {
            return;
        }

        $this->refresh();
    }

    /**
     * Ask erugo.app for the current licence and store the answer.
     */
    public function refresh(): void
    {
        $key = $this->key();
        if ($key === null) {
            return;
        }

        $state = $this->state();
        $state['checked_at'] = now()->toIso8601String();

        try {
            $response = Http::withToken($key)
                ->acceptJson()
                ->withUserAgent('Erugo/' . config('app.version'))
                ->timeout(10)
                // The key must not follow a redirect to some other host.
                ->withoutRedirecting()
                ->post(rtrim((string) config('erugo.licence_url'), '/') . '/api/licence/refresh', [
                    'instance_url' => $this->instanceUrl(),
                    'version' => config('app.version'),
                ]);
        } catch (ConnectionException $e) {
            Log::warning('Licence refresh: could not reach the licence server: ' . $e->getMessage());
            $this->writeState($this->failed($state, 'unreachable', null, self::HOUR));
            return;
        }

        $body = $response->json();
        $body = is_array($body) ? $body : [];
        $code = is_string($body['error'] ?? null) ? $body['error'] : null;
        $message = is_string($body['message'] ?? null) ? mb_substr($body['message'], 0, 500) : null;

        if ($response->status() === 200 && is_string($body['licence'] ?? null) && $body['licence'] !== '') {
            $this->write('licence', $body['licence']);
            $this->writeState([
                'domain' => $this->text($body['domain'] ?? null),
                'expires_at' => $this->date($body['expires_at'] ?? null),
                'paid_until' => $this->date($body['paid_until'] ?? null),
                'checked_at' => $state['checked_at'],
                'fetched_at' => $state['checked_at'],
                'next_check_at' => $this->in($this->clamp($body['refresh_after_seconds'] ?? null, self::HOUR, 7 * self::DAY, self::DAY)),
                'error' => null,
                'message' => null,
            ]);
            return;
        }

        if (in_array($response->status(), [401, 403], true) && in_array($code, self::REFUSALS, true)) {
            Log::warning('Licence refresh: licence server answered ' . $code . ', licence removed');
            $this->write('licence', '');
            $this->writeState([
                'checked_at' => $state['checked_at'],
                'next_check_at' => $this->in(self::DAY),
                'error' => $code,
                'message' => $message,
            ]);
            return;
        }

        // Anything else is taken as temporary: the licence server being down, a
        // rate limit, or a firewall or proxy on the way answering in its place.
        Log::warning('Licence refresh: unexpected answer from the licence server, HTTP ' . $response->status());

        if ($response->status() === 429) {
            $wait = $this->clamp($response->header('Retry-After'), 60, self::DAY, self::HOUR);
            $this->writeState($this->failed($state, 'rate_limited', $message, $wait));
            return;
        }

        $this->writeState($this->failed($state, 'unavailable', null, self::HOUR));
    }

    /**
     * What the admin settings screens show. Never includes the key.
     */
    public function status(): array
    {
        $state = $this->state();
        $hasKey = $this->hasKey();
        $licence = (string) $this->read('licence');
        $domain = $hasKey ? ($state['domain'] ?? null) : null;

        return [
            // none: nothing saved. key: fetched with a licence key.
            // manual: a licence string pasted by hand.
            'mode' => $hasKey ? 'key' : ($licence !== '' ? 'manual' : 'none'),
            'has_licence' => $licence !== '',
            'domain' => $domain,
            // This server's own address, to show beside the licence's.
            'host' => parse_url($this->instanceUrl(), PHP_URL_HOST) ?: null,
            // False when the app would turn the licence down because it was
            // issued for some other address than this server's.
            'domain_matches' => $domain ? $this->domainMatches($domain) : null,
            'expires_at' => $hasKey ? ($state['expires_at'] ?? null) : null,
            'paid_until' => $hasKey ? ($state['paid_until'] ?? null) : null,
            'checked_at' => $hasKey ? ($state['checked_at'] ?? null) : null,
            'fetched_at' => $hasKey ? ($state['fetched_at'] ?? null) : null,
            'error' => $hasKey ? ($state['error'] ?? null) : null,
            'message' => $hasKey ? ($state['message'] ?? null) : null,
            // Where the admin manages the licence: its domain, its key.
            'account_url' => rtrim((string) config('erugo.licence_url'), '/') . '/account',
        ];
    }

    private function failed(array $state, string $code, ?string $message, int $retryInSeconds): array
    {
        $state['error'] = $code;
        $state['message'] = $message;
        $state['next_check_at'] = $this->in($retryInSeconds);

        return $state;
    }

    private function key(): ?string
    {
        $stored = (string) $this->read('licence_key');
        if ($stored === '') {
            return null;
        }

        try {
            return Crypt::decryptString($stored);
        } catch (\Throwable) {
            // APP_KEY changed since the key was saved. It has to be pasted again.
            return null;
        }
    }

    private function state(): array
    {
        $state = json_decode((string) $this->read('licence_status'), true);

        return is_array($state) ? $state : [];
    }

    private function writeState(array $state): void
    {
        $this->write('licence_status', $state ? json_encode($state) : '');
    }

    // Straight from the database rather than the settings cache, which turns
    // numeric-looking values into integers.
    private function read(string $key): ?string
    {
        return Setting::where('key', $key)->value('value');
    }

    private function write(string $key, string $value): void
    {
        Setting::updateOrCreate(['key' => $key], ['value' => $value, 'group' => 'system.licence']);
    }

    private function instanceUrl(): string
    {
        return (string) ($this->settings->get('application_url') ?: config('app.url'));
    }

    /**
     * The same rule the app uses: "*" covers every address, and
     * "*.example.com" covers example.com and anything under it.
     */
    private function domainMatches(string $domain): bool
    {
        $host = parse_url($this->instanceUrl(), PHP_URL_HOST);
        if (!is_string($host)) {
            return false;
        }

        $host = strtolower($host);
        $domain = strtolower($domain);

        if ($domain === '*') {
            return true;
        }

        if (str_starts_with($domain, '*.')) {
            $base = substr($domain, 2);

            return $host === $base || str_ends_with($host, '.' . $base);
        }

        return $host === $domain;
    }

    private function in(int $seconds): string
    {
        return now()->addSeconds($seconds)->toIso8601String();
    }

    private function clamp(mixed $value, int $min, int $max, int $default): int
    {
        if (!is_numeric($value)) {
            return $default;
        }

        return max($min, min($max, (int) $value));
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? mb_substr($value, 0, 255) : null;
    }

    private function date(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }
}
