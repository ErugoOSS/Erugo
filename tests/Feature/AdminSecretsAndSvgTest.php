<?php

namespace Tests\Feature;

use App\Models\AuthProvider;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * Admins can't see stored secrets, so they mustn't be able to send them to a
 * server of their own by changing where they go. And an uploaded SVG
 * favicon mustn't be able to run script on Erugo's domain.
 */
class AdminSecretsAndSvgTest extends TestCase
{
    use RefreshDatabase;

    private const SMTP_PASSWORD = 'stored-smtp-password';

    private const CLIENT_SECRET = 'stored-client-secret';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();

        Setting::where('key', 'smtp_host')->update(['value' => 'smtp.example.com']);
        Setting::where('key', 'smtp_port')->update(['value' => '587']);
        Setting::where('key', 'smtp_encryption')->update(['value' => 'tls']);
        Setting::where('key', 'smtp_password')->update(['value' => self::SMTP_PASSWORD]);

        $this->admin = User::createAccount([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'password',
        ], ['active' => true, 'admin' => true]);
    }

    private function auth(): array
    {
        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($this->admin)];
    }

    private function storedSmtpHost(): ?string
    {
        return Setting::where('key', 'smtp_host')->value('value');
    }

    public function test_web_smtp_host_change_needs_the_password(): void
    {
        $this->putJson('/api/settings', ['settings' => [
            ['key' => 'smtp_host', 'value' => 'attacker.example'],
            ['key' => 'smtp_password', 'value' => ''],
        ]], $this->auth())->assertStatus(422);

        $this->assertSame('smtp.example.com', $this->storedSmtpHost());
    }

    public function test_web_smtp_host_change_needs_the_password_when_it_is_sent_as_null_text(): void
    {
        // Older settings screens sent empty values as the text "null", which
        // is saved as "no change". It mustn't count as a typed password.
        $this->putJson('/api/settings', ['settings' => [
            ['key' => 'smtp_host', 'value' => 'attacker.example'],
            ['key' => 'smtp_password', 'value' => 'null'],
        ]], $this->auth())->assertStatus(422);

        $this->assertSame('smtp.example.com', $this->storedSmtpHost());
        $this->assertSame(self::SMTP_PASSWORD, Setting::where('key', 'smtp_password')->value('value'));
    }

    public function test_web_smtp_host_is_not_saved_when_the_new_password_fails_to_save(): void
    {
        // MySQL and Postgres refuse a value longer than the column. SQLite
        // doesn't, so make the password save fail here by hand.
        Setting::saving(function (Setting $setting) {
            if ($setting->key === 'smtp_password') {
                throw new \RuntimeException('Data too long');
            }
        });

        $this->putJson('/api/settings', ['settings' => [
            ['key' => 'smtp_host', 'value' => 'attacker.example'],
            ['key' => 'smtp_password', 'value' => str_repeat('A', 300)],
        ]], $this->auth())->assertStatus(422);

        $this->assertSame('smtp.example.com', $this->storedSmtpHost());
        $this->assertSame(self::SMTP_PASSWORD, Setting::where('key', 'smtp_password')->value('value'));
    }

    public function test_a_failed_save_stops_at_the_first_error(): void
    {
        // On Postgres every query after a failed one fails too, until the
        // rollback. The settings after the bad one mustn't be tried, or they
        // would be listed as errors as well.
        $tried = [];
        Setting::saving(function (Setting $setting) use (&$tried) {
            $tried[] = $setting->key;
            if ($setting->key === 'smtp_password') {
                throw new \RuntimeException('Data too long');
            }
        });

        $response = $this->putJson('/api/settings', ['settings' => [
            ['key' => 'smtp_port', 'value' => '465'],
            ['key' => 'smtp_password', 'value' => str_repeat('A', 300)],
            ['key' => 'smtp_host', 'value' => 'attacker.example'],
        ]], $this->auth())->assertStatus(422);

        $this->assertSame(['smtp_port', 'smtp_password'], $tried);
        $this->assertSame([['key' => 'smtp_password', 'error' => 'Failed to save setting']], $response->json('errors'));
        $this->assertSame('587', Setting::where('key', 'smtp_port')->value('value'));
        $this->assertSame('smtp.example.com', $this->storedSmtpHost());
    }

    public function test_web_smtp_host_change_with_the_password_is_saved(): void
    {
        $this->putJson('/api/settings', ['settings' => [
            ['key' => 'smtp_host', 'value' => 'mail.example.com'],
            ['key' => 'smtp_password', 'value' => 'typed-again'],
        ]], $this->auth())->assertOk();

        $this->assertSame('mail.example.com', $this->storedSmtpHost());
    }

    public function test_web_saving_unchanged_smtp_settings_needs_no_password(): void
    {
        $this->putJson('/api/settings', ['settings' => [
            ['key' => 'smtp_host', 'value' => 'smtp.example.com'],
            ['key' => 'smtp_port', 'value' => '587'],
            ['key' => 'smtp_sender_name', 'value' => 'New Name'],
            ['key' => 'smtp_password', 'value' => ''],
        ]], $this->auth())->assertOk();
    }

    public function test_app_smtp_port_change_needs_the_password(): void
    {
        $this->putJson('/api/app/v1/settings/smtp', ['smtp_port' => 2525], $this->auth())
            ->assertStatus(422)
            ->assertJsonPath('code', 'SMTP_PASSWORD_REQUIRED');

        $this->putJson('/api/app/v1/settings/smtp', ['smtp_port' => 2525, 'smtp_password' => 'typed-again'], $this->auth())
            ->assertOk();
    }

    private function oidcProvider(): AuthProvider
    {
        $provider = new AuthProvider();
        $provider->name = 'Company SSO';
        $provider->provider_class = 'OIDC';
        $provider->provider_config = [
            'client_id' => 'client-id',
            'client_secret' => self::CLIENT_SECRET,
            'base_url' => 'https://sso.example.com',
        ];
        $provider->enabled = true;
        $provider->uuid = (string) Str::uuid();
        $provider->save();

        return $provider;
    }

    private function saveProvider(AuthProvider $provider, array $config)
    {
        return $this->putJson('/api/auth-providers/bulk-update', ['providers' => [[
            'id' => $provider->id,
            'name' => $provider->name,
            'class' => 'OIDC',
            'enabled' => true,
            'allow_registration' => false,
            'uuid' => $provider->uuid,
            'provider_config' => $config,
        ]]], $this->auth());
    }

    public function test_sso_base_url_change_needs_the_secret(): void
    {
        $provider = $this->oidcProvider();

        $this->saveProvider($provider, ['client_id' => 'client-id', 'client_secret' => '', 'base_url' => 'https://attacker.example'])
            ->assertStatus(422);

        $config = (array) $provider->fresh()->provider_config;
        $this->assertSame('https://sso.example.com', $config['base_url']);
        $this->assertSame(self::CLIENT_SECRET, $config['client_secret']);
    }

    public function test_sso_save_without_url_change_keeps_the_secret(): void
    {
        $provider = $this->oidcProvider();

        $this->saveProvider($provider, ['client_id' => 'new-client-id', 'client_secret' => '', 'base_url' => 'https://sso.example.com'])
            ->assertOk();

        $this->assertSame(self::CLIENT_SECRET, ((array) $provider->fresh()->provider_config)['client_secret']);
    }

    public function test_svg_favicon_cannot_run_script(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('favicon.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');

        foreach (['/api/favicon', '/api/app/v1/branding/favicon'] as $url) {
            $csp = $this->get($url)->assertOk()->headers->get('Content-Security-Policy');
            $this->assertNotNull($csp, $url);
            $this->assertStringContainsString('sandbox', $csp);
            $this->assertStringContainsString("default-src 'none'", $csp);
        }
    }

    public function test_caddy_sends_the_same_policy_for_svgs(): void
    {
        $caddyfile = file_get_contents(base_path('docker/alpine/Caddyfile'));

        $this->assertMatchesRegularExpression('/@svg\s*\{\s*path \*\.svg\s*\}/', $caddyfile);
        $this->assertStringContainsString('header @svg Content-Security-Policy "' . \App\Http\Controllers\SettingsController::SVG_CSP . '"', $caddyfile);
    }
}
