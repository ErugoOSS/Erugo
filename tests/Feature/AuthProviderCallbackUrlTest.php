<?php

namespace Tests\Feature;

use App\Models\AuthProvider;
use App\Models\Setting;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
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
        $this->assertSame(
            'https://files.example.com/auth/provider/' . $this->provider->id . '/login?via_application_url=1',
            $this->loginLocation('http://files.example.com')
        );
    }

    public function test_linking_through_another_address_starts_again_on_the_application_url(): void
    {
        $this->setApplicationUrl('https://files.example.com/');

        $this->get('http://192.168.1.50:9998/auth/provider/' . $this->provider->id . '/link')
            ->assertRedirect('https://files.example.com/auth/provider/' . $this->provider->id . '/link?via_application_url=1');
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
