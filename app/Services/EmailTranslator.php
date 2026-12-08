<?php

namespace App\Services;

use App\Models\Setting;

/**
 * Texts of the emails, one JSON file per language.
 *
 * Shipped languages are in lang/emails/<code>.json. What an admin adds or edits
 * is in storage/templates/lang/<code>.json and wins. English fills the gaps, so
 * a partly translated language still sends complete emails.
 *
 * Nothing is cached: the queue worker that sends mail runs for days and has to
 * see an admin's edits.
 */
class EmailTranslator
{
    public const FALLBACK = 'en';

    /** Subjects the settings seeder stores. One of these means "not changed". */
    private const SEEDED_SUBJECTS = [
        'accountCreatedMail' => 'Account Created! Set your password',
        'emailVerificationMail' => 'Verify your email address',
        'liveshareInviteMail' => 'You have been invited to a liveshare',
        'passwordResetMail' => 'Reset your password',
        'reverseShareInviteMail' => 'You have been invited to share files',
        'shareCreatedMail' => 'Files have been shared with you',
        'shareDeletedWarningMail' => 'Your share has been deleted',
        'shareDeletionWarningMail' => 'Your share will be deleted soon',
        'shareDownloadedMail' => 'Your share has been downloaded',
        'shareExpiredWarningMail' => 'Your share has expired',
        'shareExpiryWarningMail' => 'Your share will expire soon',
    ];

    private const SEEDED_FALLBACK_TEXT = "If you're having trouble with the button above, copy and paste the URL below into your web browser.";

    public static function shippedPath(string $code): string
    {
        return base_path("lang/emails/{$code}.json");
    }

    public static function customPath(string $code): string
    {
        return storage_path("templates/lang/{$code}.json");
    }

    public static function isValidCode(string $code): bool
    {
        return (bool) preg_match('/^[a-z]{2,3}(-[A-Za-z]{2,4})?$/D', $code);
    }

    public static function exists(string $code): bool
    {
        return self::isValidCode($code)
            && (is_file(self::shippedPath($code)) || is_file(self::customPath($code)));
    }

    /** The language an admin picked for emails only, or null. */
    public static function override(): ?string
    {
        $code = (string) app(SettingsService::class)->get('email_language');

        return self::exists($code) ? $code : null;
    }

    /**
     * Language of the emails: the one picked for them, else the language of the
     * instance, else English when there are no texts for it.
     */
    public static function locale(): string
    {
        $code = trim((string) app(SettingsService::class)->get('default_language'));

        return self::override() ?? (self::exists($code) ? $code : self::FALLBACK);
    }

    private static function read(string $path): array
    {
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($data) ? array_filter($data, 'is_string') : [];
    }

    /** What an admin has changed or added for this language. */
    public static function customLines(string $code): array
    {
        return self::isValidCode($code) ? self::read(self::customPath($code)) : [];
    }

    /** The texts a language defines itself, without English filling the gaps. */
    public static function ownLines(string $code): array
    {
        return self::isValidCode($code)
            ? array_merge(self::read(self::shippedPath($code)), self::read(self::customPath($code)))
            : [];
    }

    /** Every text in a language. */
    public static function lines(string $code): array
    {
        $english = self::ownLines(self::FALLBACK);

        return $code === self::FALLBACK ? $english : array_merge($english, self::ownLines($code));
    }

    /** Every available language as code => name. */
    public static function languages(): array
    {
        $languages = [];
        foreach ([base_path('lang/emails'), storage_path('templates/lang')] as $dir) {
            foreach (glob("{$dir}/*.json") ?: [] as $file) {
                $code = basename($file, '.json');
                if (self::isValidCode($code)) {
                    $languages[$code] = self::ownLines($code)['_meta.name'] ?? $code;
                }
            }
        }
        ksort($languages);

        return $languages;
    }

    /**
     * A text, HTML escaped, with its {placeholders} replaced by escaped values.
     * A numeric "count" picks the _one or _other form, and "greeting" without a
     * name uses the anonymous form.
     */
    public static function t(string $key, array $params = []): string
    {
        $lines = self::lines(self::locale());

        // Only plain values: an admin template must not be able to print a
        // whole object by passing it as a placeholder.
        $params = array_map(fn ($value) => is_scalar($value) ? (string) $value : '', $params);

        if ($key === 'greeting' && trim($params['name'] ?? '') === '') {
            $key = 'greeting_anonymous';
        }
        if (isset($params['count']) && is_numeric($params['count'])) {
            $variant = $key . ((int) $params['count'] === 1 ? '_one' : '_other');
            if (isset($lines[$variant])) {
                $key = $variant;
            }
        }

        $replace = [];
        foreach ($params as $name => $value) {
            $replace['{' . $name . '}'] = htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        }

        return strtr(htmlspecialchars($lines[$key] ?? $key, ENT_QUOTES, 'UTF-8'), $replace);
    }

    /** The translated subject, before any change by an admin. */
    public static function defaultSubject(string $name): string
    {
        return self::lines(self::locale())["subject.{$name}"] ?? self::SEEDED_SUBJECTS[$name] ?? $name;
    }

    /** A subject an admin wrote wins over the translation. */
    public static function subject(string $name): string
    {
        $stored = (string) Setting::where('key', "email_subject_{$name}.twig")->value('value');

        return $stored === '' || $stored === (self::SEEDED_SUBJECTS[$name] ?? null)
            ? self::defaultSubject($name)
            : $stored;
    }

    /** What to store when an admin saves this subject. */
    public static function subjectToStore(string $name, string $subject): string
    {
        return $subject === self::defaultSubject($name)
            ? (self::SEEDED_SUBJECTS[$name] ?? $subject)
            : $subject;
    }

    /** The line above the plain link: the admin's own, or the translation. */
    public static function fallbackText(): string
    {
        $stored = (string) Setting::where('key', 'email_template_fallback_text')->value('value');

        return $stored === '' || $stored === self::SEEDED_FALLBACK_TEXT
            ? (self::lines(self::locale())['fallback'] ?? self::SEEDED_FALLBACK_TEXT)
            : $stored;
    }
}
