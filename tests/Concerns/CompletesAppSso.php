<?php

namespace Tests\Concerns;

use App\Models\AuthProvider;

trait CompletesAppSso
{
    /**
     * What the browser does after the provider: its callback, which sends it
     * back to the app. Returns the code in the app link, Erugo's own, which
     * the app swaps on external/complete.
     */
    protected function appSsoCode(AuthProvider $provider, string $state, string $providerCode = 'provider-code'): string
    {
        $location = $this->get("/auth/provider/{$provider->uuid}/callback?" . http_build_query([
            'code' => $providerCode,
            'state' => $state,
        ]))->assertRedirect()->headers->get('Location');

        $this->assertStringStartsWith('erugo://auth-callback?', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame($state, $query['state']);

        return $query['code'];
    }
}
