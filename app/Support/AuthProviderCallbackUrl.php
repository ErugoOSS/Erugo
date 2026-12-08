<?php

namespace App\Support;

use App\Services\SettingsService;

class AuthProviderCallbackUrl
{
    // The Application URL the database seeder writes; not a real address.
    private const SEEDED_PLACEHOLDER = 'http://localhost:9199';

    /**
     * The URL an auth provider sends the user back to after sign-in.
     *
     * The provider settings page has long shown this URL built from the
     * Application URL setting, but the redirect itself used route(), which
     * takes the host of the current request. Opening Erugo through a local
     * IP or an internal name then sent a different callback URL than the one
     * registered with the provider, and the provider refused it (#140). Both
     * now use the Application URL. route() remains the fallback while that
     * setting is empty, not a URL, or still the placeholder the database
     * seeder writes, so installs that never set it keep the callback URL
     * they had.
     */
    public static function for(string $providerUuid): string
    {
        $applicationUrl = self::applicationUrl();

        if ($applicationUrl !== null) {
            return $applicationUrl . '/auth/provider/' . $providerUuid . '/callback';
        }

        return route('social.provider.callback', ['provider' => $providerUuid]);
    }

    /**
     * The Application URL without a trailing slash, or null while it is
     * empty, not a URL, or still the seeder's placeholder.
     */
    public static function applicationUrl(): ?string
    {
        $applicationUrl = rtrim((string) app(SettingsService::class)->get('application_url'), '/');

        if ($applicationUrl === ''
            || $applicationUrl === self::SEEDED_PLACEHOLDER
            || !filter_var($applicationUrl, FILTER_VALIDATE_URL)) {
            return null;
        }

        return $applicationUrl;
    }

    /**
     * scheme://host[:port] of a URL, lower-case, default ports left out, so
     * two spellings of the same origin compare equal.
     */
    public static function origin(string $url): ?string
    {
        $parts = parse_url($url);
        if (empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $origin = $scheme . '://' . strtolower($parts['host']);
        $port = $parts['port'] ?? null;
        if ($port !== null && !(($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443))) {
            $origin .= ':' . $port;
        }

        return $origin;
    }
}
