<?php

namespace Tests\Feature;

use App\Models\AuthProvider;
use App\Models\Setting;
use App\Models\User;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * The callback URL sent to an auth provider must be the one the provider
 * settings page shows, built from the Application URL, not from whatever host
 * Erugo happened to be opened through (#140).
 */
class AuthProviderCallbackUrlTest extends TestCase
{
    use RefreshDatabase;

    private AuthProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();

        $this->provider = new AuthProvider();
        $this->provider->name = 'Google';
        $this->provider->provider_class = 'Google';
        $this->provider->provider_config = ['client_id' => 'client-id', 'client_secret' => 'client-secret'];
        $this->provider->enabled = true;
        $this->provider->uuid = (string) Str::uuid();
        $this->provider->save();
    }

    private function setApplicationUrl(string $url): void
    {
        Setting::updateOrCreate(['key' => 'application_url'], ['value' => $url]);
        app(SettingsService::class)->clearCache();
    }

    private function loginLocation(string $origin, string $query = ''): string
    {
        return (string) $this->get($origin . '/auth/provider/' . $this->provider->id . '/login' . $query)
            ->assertRedirect()
            ->headers->get('Location');
    }

    private function redirectUri(string $origin = 'http://192.168.1.50:9998', string $query = ''): string
    {
        // By default opened through a local address, not the public one.
        $location = $this->loginLocation($origin, $query);
        $this->assertStringNotContainsString('/auth/provider/', (string) parse_url($location, PHP_URL_PATH));
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return $query['redirect_uri'] ?? '';
    }

    public function test_redirect_uses_the_application_url(): void
    {
        $this->setApplicationUrl('https://files.example.com/');

        $this->assertSame(
            'https://files.example.com/auth/provider/' . $this->provider->uuid . '/callback',
            $this->redirectUri('https://files.example.com')
        );
    }

    public function test_login_through_another_address_starts_again_on_the_application_url(): void
    {
        // The provider returns to the Application URL, and the state cookie
        // has to be there, so the flow can't start on the local address.
        $this->setApplicationUrl('https://files.example.com/');

        $this->assertSame(
            'https://files.example.com/auth/provider/' . $this->provider->id . '/login?via_application_url=1',
            $this->loginLocation('http://192.168.1.50:9998')
        );
        // Same host on another (non-default) port is another address too.
        $this->assertSame(
            'https://files.example.com/auth/provider/' . $this->provider->id . '/login?via_application_url=1',
            $this->loginLocation('https://files.example.com:8443')
        );
    }

    public function test_login_on_the_application_host_over_another_scheme_is_not_redirected(): void
    {
        // A TLS proxy that doesn't pass on the protocol makes an https
        // request look like http, even with the port it came in on.
        $this->setApplicationUrl('https://files.example.com/');
        $callback = 'https://files.example.com/auth/provider/' . $this->provider->uuid . '/callback';

        $this->assertSame($callback, $this->redirectUri('http://files.example.com'));
        $this->assertSame($callback, $this->redirectUri('http://files.example.com:443'));

        $this->setApplicationUrl('http://files.example.com:80');
        $this->assertSame($callback, $this->redirectUri('https://files.example.com'));
    }

    public function test_login_redirect_goes_to_https_like_the_callback(): void
    {
        $this->setApplicationUrl('http://files.example.com/');

        $this->assertSame(
            'https://files.example.com/auth/provider/' . $this->provider->id . '/login?via_application_url=1',
            $this->loginLocation('http://192.168.1.50:9998')
        );
    }

    public function test_loopback_application_url_counts_as_unset(): void
    {
        // The setup wizard saves the address setup ran on, often localhost.
        foreach (['http://localhost:9998', 'http://127.0.0.1:9998', 'http://[::1]:9998'] as $url) {
            $this->setApplicationUrl($url);

            $this->assertSame(
                'https://files.example.com/auth/provider/' . $this->provider->uuid . '/callback',
                $this->redirectUri('https://files.example.com'),
                $url
            );
        }
    }

    public function test_callback_is_https_even_when_the_application_url_is_http(): void
    {
        $this->setApplicationUrl('http://files.example.com:8080/');

        $this->assertSame(
            'https://files.example.com:8080/auth/provider/' . $this->provider->uuid . '/callback',
            $this->redirectUri('http://files.example.com:8080')
        );
    }

    public function test_app_flow_sends_the_same_https_callback(): void
    {
        $this->setApplicationUrl('http://files.example.com/');

        $authorizationUrl = $this->postJson('http://192.168.1.50:9998/api/app/v1/auth/external/initiate', [
            'provider_id' => $this->provider->id,
            'callback_scheme' => 'erugo',
        ])->assertOk()->json('data.authorization_url');
        parse_str((string) parse_url((string) $authorizationUrl, PHP_URL_QUERY), $query);

        $this->assertSame('https://files.example.com/auth/provider/' . $this->provider->uuid . '/callback', $query['redirect_uri'] ?? null);
    }

    public function test_settings_page_shows_the_callback_url_that_is_sent(): void
    {
        $this->setApplicationUrl('http://files.example.com/');
        $admin = User::createAccount([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'password',
        ], ['active' => true, 'admin' => true]);
        $auth = ['Authorization' => 'Bearer ' . JWTAuth::fromUser($admin)];

        $sent = $this->redirectUri('http://files.example.com');
        $this->assertSame('https://files.example.com/auth/provider/' . $this->provider->uuid . '/callback', $sent);

        $listed = collect($this->getJson('/api/auth-providers', $auth)->assertOk()->json('data.authProviders'))
            ->firstWhere('uuid', $this->provider->uuid);
        $this->assertSame($sent, $listed['callback_url'] ?? null);

        $this->getJson('/api/auth-providers/' . $this->provider->uuid . '/callback-url', $auth)
            ->assertOk()
            ->assertJsonPath('data.callbackUrl', $sent);
    }

    public function test_linking_through_another_address_starts_again_on_the_application_url(): void
    {
        $this->setApplicationUrl('https://files.example.com/');

        $this->get('http://192.168.1.50:9998/auth/provider/' . $this->provider->id . '/link')
            ->assertRedirect('https://files.example.com/auth/provider/' . $this->provider->id . '/link?via_application_url=1');
    }

    public function test_linking_without_a_sign_in_on_the_application_url_says_where_to_sign_in(): void
    {
        $this->setApplicationUrl('http://files.example.com/');

        // Sent here from another address: the sign-in there doesn't carry over.
        $this->get('https://files.example.com/auth/provider/' . $this->provider->id . '/link?via_application_url=1')
            ->assertRedirect('/')
            ->assertSessionHas('error', 'Sign in at https://files.example.com, then link the account again in your profile.')
            ->assertSessionHas('error_key', 'auth.sign_in_here_to_link_accounts');

        // Opened here directly: the generic message as before.
        $this->get('https://files.example.com/auth/provider/' . $this->provider->id . '/link')
            ->assertRedirect('/')
            ->assertSessionHas('error', 'Authentication failed. Please try again.')
            ->assertSessionMissing('error_key');
    }

    public function test_login_on_the_application_url_is_not_redirected(): void
    {
        $this->setApplicationUrl('https://Files.Example.com:443/');

        $this->assertNotSame('', $this->redirectUri('https://files.example.com'));
    }

    public function test_login_redirect_cannot_loop_behind_a_proxy_that_hides_the_host(): void
    {
        // After the redirect, a proxy that doesn't pass on the original host
        // still shows the request as coming from elsewhere.
        $this->setApplicationUrl('https://files.example.com/');

        $this->assertSame(
            'https://files.example.com/auth/provider/' . $this->provider->uuid . '/callback',
            $this->redirectUri('http://192.168.1.50:9998', '?via_application_url=1')
        );
    }

    public function test_redirect_falls_back_to_the_request_host_without_application_url(): void
    {
        $this->setApplicationUrl('');

        $this->assertStringEndsWith('/auth/provider/' . $this->provider->uuid . '/callback', $this->redirectUri());
        $this->assertStringContainsString('192.168.1.50', $this->redirectUri());
    }

    public function test_redirect_falls_back_to_the_request_host_while_application_url_is_the_seeded_placeholder(): void
    {
        $this->setApplicationUrl('http://localhost:9199');

        $this->assertStringEndsWith('/auth/provider/' . $this->provider->uuid . '/callback', $this->redirectUri());
        $this->assertStringContainsString('192.168.1.50', $this->redirectUri());
    }
}
