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

    private function redirectUri(): string
    {
        // Opened through a local address, not the public one.
        $location = $this->get('http://192.168.1.50:9998/auth/provider/' . $this->provider->id . '/login')
            ->assertRedirect()
            ->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return $query['redirect_uri'] ?? '';
    }

    public function test_redirect_uses_the_application_url(): void
    {
        $this->setApplicationUrl('https://files.example.com/');

        $this->assertSame(
            'https://files.example.com/auth/provider/' . $this->provider->uuid . '/callback',
            $this->redirectUri()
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
