<?php

namespace App\Support;

use App\Services\SettingsService;

/**
 * The address share links start with.
 *
 * By default a share link is built from the address Erugo is used on: the
 * application URL in emails, the address in the browser in the web app.
 * People who upload over a LAN address then get LAN links, and some admins
 * want shares served from a different domain than the app (#212). For them
 * the share_url_base setting (Settings > System > Shares) holds the address
 * every share link starts with. Empty means "as before".
 */
final class ShareLinks
{
    public const SETTING = 'share_url_base';

    public const MAX_LENGTH = 255;

    /**
     * What an admin typed, tidied up: no surrounding spaces and no single
     * trailing slash (https://files.example.com/ is fine, anything after the
     * host is not). Empty (or null, or the text "null") comes back as ''.
     */
    public static function normalise(mixed $value): string
    {
        if (!is_string($value) || $value === 'null') {
            return '';
        }

        $value = trim($value);

        return str_ends_with($value, '/') ? substr($value, 0, -1) : $value;
    }

    /**
     * Why a (normalised) value can't be used, or null if it can. Empty is
     * fine: it turns the setting off.
     */
    public static function validationError(string $value): ?string
    {
        if ($value === '') {
            return null;
        }

        $message = 'Share link address must be http:// or https:// with a host name and an optional port, e.g. https://files.example.com, without a path, ?query or #fragment.';

        if (strlen($value) > self::MAX_LENGTH) {
            return 'Share link address may not be longer than ' . self::MAX_LENGTH . ' characters.';
        }

        if (str_contains($value, '?') || str_contains($value, '#')
            || filter_var($value, FILTER_VALIDATE_URL) === false) {
            return $message;
        }

        $parts = parse_url($value);
        $scheme = strtolower($parts['scheme'] ?? '');

        if (!in_array($scheme, ['http', 'https'], true)
            || empty($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])) {
            return $message;
        }

        // Only scheme, host and port: Erugo serves its pages, scripts and API
        // from the root of a domain, so a share page under a path would not
        // load. This can be relaxed if Erugo learns to run under a path.
        if (($parts['path'] ?? '') !== '') {
            return 'Share link address can\'t contain a path: Erugo serves its pages and API from the root of a domain. Use only the scheme, host and optional port, e.g. https://files.example.com';
        }

        return null;
    }

    /**
     * The configured address, or '' when the setting is empty.
     */
    public static function configured(): string
    {
        return self::normalise(app(SettingsService::class)->get(self::SETTING));
    }

    /**
     * The address share links in emails start with: the configured address,
     * otherwise the application URL, as before this setting existed.
     */
    public static function base(): string
    {
        $configured = self::configured();
        if ($configured !== '') {
            return $configured;
        }

        return (string) (app(SettingsService::class)->get('application_url') ?? '');
    }
}
