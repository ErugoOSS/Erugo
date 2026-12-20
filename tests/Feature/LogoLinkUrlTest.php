<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Settings\SettingAccess;
use App\Settings\SettingVisibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * logo_link_url: where the logo at the top of the page links to (#405). It
 * ends up as an href on pages anyone can open, so only http(s) addresses may
 * be saved, through the web settings screen and the app API alike.
 */
class LogoLinkUrlTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
    }

    private function adminHeaders(): array
    {
        $admin = User::createAccount([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'password',
        ], ['active' => true, 'admin' => true]);

        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($admin->fresh())];
    }

    private function value(): ?string
    {
        return Setting::where('key', 'logo_link_url')->value('value');
    }

    public function test_it_is_empty_by_default_and_public(): void
    {
        $this->assertNull($this->value());
        $this->assertSame('ui.logo', Setting::where('key', 'logo_link_url')->value('group'));
        $this->assertSame(SettingVisibility::Public, SettingAccess::visibility('logo_link_url'));
    }

    public function test_the_settings_screen_refuses_links_that_are_not_http(): void
    {
        $headers = $this->adminHeaders();

        foreach ([
            'javascript:alert(1)',
            'JavaScript://example.com/%0Aalert(1)',
            'data:text/html,<script>alert(1)</script>',
            '//example.com',
            'example.com',
            'ftp://example.com',
            'https://example.com/' . str_repeat('a', 250),
        ] as $bad) {
            $this->putJson('/api/settings', ['settings' => [
                ['key' => 'logo_link_url', 'value' => $bad],
            ]], $headers)
                ->assertStatus(422)
                ->assertJsonPath('errors.0.key', 'logo_link_url');
        }

        $this->assertNull($this->value());
    }

    public function test_the_settings_screen_saves_and_clears_a_web_address(): void
    {
        $headers = $this->adminHeaders();

        $this->putJson('/api/settings', ['settings' => [
            ['key' => 'logo_link_url', 'value' => 'https://example.com/portfolio'],
        ]], $headers)->assertOk();
        $this->assertSame('https://example.com/portfolio', $this->value());

        $this->get('/')->assertSee('&quot;logo_link_url&quot;:&quot;https:\/\/example.com\/portfolio&quot;', false);

        $this->putJson('/api/settings', ['settings' => [
            ['key' => 'logo_link_url', 'value' => ''],
        ]], $headers)->assertOk();
        $this->assertSame('', (string) $this->value());
    }

    public function test_the_app_api_uses_the_same_rules(): void
    {
        $headers = $this->adminHeaders();

        // Present as null, not missing, so apps can tell the server has it
        $branding = $this->getJson('/api/app/v1/settings/branding', $headers)->assertOk()->json('data');
        $this->assertArrayHasKey('logo_link_url', $branding);
        $this->assertNull($branding['logo_link_url']);

        $this->putJson('/api/app/v1/settings/branding', ['logo_link_url' => 'javascript:alert(1)'], $headers)
            ->assertStatus(422)
            ->assertJsonValidationErrors('logo_link_url');
        $this->assertNull($this->value());

        $this->putJson('/api/app/v1/settings/branding', ['logo_link_url' => 'https://example.com'], $headers)
            ->assertOk()
            ->assertJsonPath('data.logo_link_url', 'https://example.com');
        $this->assertSame('https://example.com', $this->value());
    }
}
