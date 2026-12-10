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
     * they had. Host, port and path come from there; the scheme is always
     * https, as it was before (see withHttps()). The settings page shows the
     * result of this method too, so admins register the URL that is sent.
     */
    public static function for(string $providerUuid): string
    {
        $applicationUrl = self::applicationUrl();

        $url = $applicationUrl !== null
            ? $applicationUrl . '/auth/provider/' . $providerUuid . '/callback'
            : route('social.provider.callback', ['provider' => $providerUuid]);

        return self::withHttps($url);
    }

    /**
     * A route on the Application URL, with https like the callback, or null
     * while the Application URL is unset (see applicationUrl()).
     */
    public static function onApplicationUrl(string $path): ?string
    {
        $applicationUrl = self::applicationUrl();

        return $applicationUrl === null ? null : self::withHttps($applicationUrl . $path);
    }

    /**
     * The Application URL without a trailing slash, or null while it is
     * empty, not a URL, still the seeder's placeholder, or a loopback address.
     *
     * The setup wizard saves the address setup was opened on, which is often
     * localhost before a proxy is in place. Such a value is never where other
     * users reach Erugo; using the request host instead gives the same result
     * for someone who really is on localhost.
     */
    public static function applicationUrl(): ?string
    {
        $applicationUrl = rtrim((string) app(SettingsService::class)->get('application_url'), '/');

        if ($applicationUrl === ''
            || $applicationUrl === self::SEEDED_PLACEHOLDER
            || !filter_var($applicationUrl, FILTER_VALIDATE_URL)
            || self::isLoopback((string) parse_url($applicationUrl, PHP_URL_HOST))) {
            return null;
        }

        return $applicationUrl;
    }

    private static function isLoopback(string $host): bool
    {
        $host = strtolower(trim($host, '[]'));

        return $host === 'localhost'
            || str_ends_with($host, '.localhost')
            || $host === '::1'
            || (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && str_starts_with($host, '127.'));
    }

    /**
     * Host and port of a URL, lower-case, to tell whether a request came in
     * on the Application URL.
     *
     * The scheme is left out: behind a TLS proxy that doesn't pass on the
     * protocol, Erugo sees http for an https address, and session cookies
     * belong to the host, not the scheme. Ports 80 and 443 count as no port
     * whatever the scheme, so http://host:80, https://host:443, https://host
     * and a proxied http://host:443 all give "host". Any other port is kept
     * and has to match.
     */
    public static function hostAndPort(string $url): ?string
    {
        $parts = parse_url($url);
        if ($parts === false || empty($parts['host'])) {
            return null;
        }

        $port = $parts['port'] ?? null;

        return strtolower($parts['host']) . ($port !== null && $port !== 80 && $port !== 443 ? ':' . $port : '');
    }

    /**
     * The callback URL with https, as Erugo has always sent it: providers
     * expect https callbacks, and Erugo is normally served behind TLS even
     * when the Application URL or the request says http. An explicit port 80
     * or 443 is dropped with the scheme; any other port stays.
     */
    private static function withHttps(string $url): string
    {
        $parts = parse_url($url);
        if ($parts === false || empty($parts['host'])) {
            return $url;
        }

        $port = $parts['port'] ?? null;

        return 'https://' . $parts['host']
            . ($port !== null && $port !== 80 && $port !== 443 ? ':' . $port : '')
            . ($parts['path'] ?? '')
            . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }
}
