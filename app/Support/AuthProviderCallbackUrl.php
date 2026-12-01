<?php

namespace App\Support;

use App\Services\SettingsService;

class AuthProviderCallbackUrl
{
    /**
     * The URL an auth provider sends the user back to after sign-in.
     *
     * The provider settings page has long shown this URL built from the
     * Application URL setting, but the redirect itself used route(), which
     * takes the host of the current request. Opening Erugo through a local
     * IP or an internal name then sent a different callback URL than the one
     * registered with the provider, and the provider refused it (#140). Both
     * now use the Application URL. route() remains the fallback while that
     * setting is empty or not a URL.
     */
    public static function for(string $providerUuid): string
    {
        $applicationUrl = rtrim((string) app(SettingsService::class)->get('application_url'), '/');

        if ($applicationUrl !== '' && filter_var($applicationUrl, FILTER_VALIDATE_URL)) {
            return $applicationUrl . '/auth/provider/' . $providerUuid . '/callback';
        }

        return route('social.provider.callback', ['provider' => $providerUuid]);
    }
}
