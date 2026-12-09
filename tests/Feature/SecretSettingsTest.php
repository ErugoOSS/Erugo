<?php

namespace Tests\Feature;

use App\Models\AuthProvider;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Admins can change SMTP and SSO credentials but must never be sent the
 * stored values. A save only touches a secret when it is explicitly asked to.
 */
class SecretSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const SMTP_PASSWORD = 'smtp-password-do-not-leak';
    private const CLIENT_SECRET = 'client-secret-do-not-leak';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();

        Setting::where('key', 'smtp_password')->update(['value' => self::SMTP_PASSWORD]);
    }

    private function adminToken(): string
    {
        User::createAccount([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'password',
        ], ['active' => true, 'admin' => true]);

        return $this->postJson('/api/auth/login', [
            'email' => 'admin@example.com',
            'password' => 'password',
        ])->assertOk()->json('data.access_token');
    }

    private function smtpPassword(): ?string
    {
        return Setting::where('key', 'smtp_password')->value('value');
    }

    private function makeProvider(): AuthProvider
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

    private function providerPayload(AuthProvider $provider, array $config): array
    {
        return ['providers' => [[
            'id' => $provider->id,
            'name' => $provider->name,
            'class' => 'OIDC',
            'enabled' => true,
            'allow_registration' => false,
            'uuid' => $provider->uuid,
            'provider_config' => $config,
        ]]];
    }

    public function test_group_read_does_not_send_smtp_password(): void
    {
        $token = $this->adminToken();

        $response = $this->withToken($token)->getJson('/api/settings/group/system.*')->assertOk();

        $this->assertStringNotContainsString(self::SMTP_PASSWORD, $response->getContent());

        $password = collect($response->json('data.settings'))->firstWhere('key', 'smtp_password');
        $this->assertSame('', $password['value']);
        $this->assertTrue($password['is_set']);

        // The rest of the SMTP form still comes down.
        $host = collect($response->json('data.settings'))->firstWhere('key', 'smtp_host');
        $this->assertArrayNotHasKey('is_set', $host);
    }

    public function test_single_read_does_not_send_smtp_password(): void
    {
        $token = $this->adminToken();

        $response = $this->withToken($token)->getJson('/api/settings/smtp_password')->assertOk();

        $this->assertStringNotContainsString(self::SMTP_PASSWORD, $response->getContent());
        $this->assertSame('', $response->json('data.setting.value'));
        $this->assertTrue($response->json('data.setting.is_set'));
    }

    public function test_is_set_is_false_when_no_password_is_stored(): void
    {
        Setting::where('key', 'smtp_password')->update(['value' => '']);
        $token = $this->adminToken();

        $response = $this->withToken($token)->getJson('/api/settings/smtp_password')->assertOk();

        $this->assertFalse($response->json('data.setting.is_set'));
    }

    public function test_previous_value_is_never_sent(): void
    {
        $token = $this->adminToken();

        $this->withToken($token)->putJson('/api/settings', [
            'settings' => [['key' => 'smtp_password', 'value' => 'new-password']],
        ])->assertOk();

        $response = $this->withToken($token)->getJson('/api/settings/group/system.*')->assertOk();

        $this->assertStringNotContainsString(self::SMTP_PASSWORD, $response->getContent());
        $this->assertStringNotContainsString('new-password', $response->getContent());
        $this->assertArrayNotHasKey('previous_value', $response->json('data.settings.0'));
    }

    public function test_a_replaced_password_is_not_kept(): void
    {
        $token = $this->adminToken();

        $this->withToken($token)->putJson('/api/settings', [
            'settings' => [['key' => 'smtp_password', 'value' => 'new-password']],
        ])->assertOk();
        $this->assertNull(Setting::where('key', 'smtp_password')->value('previous_value'));

        $this->withToken($token)->putJson('/api/settings', [
            'settings' => [['key' => 'smtp_password', 'value' => '', 'clear' => true]],
        ])->assertOk();
        $this->assertNull(Setting::where('key', 'smtp_password')->value('previous_value'));

        $this->withToken($token)->putJson('/api/app/v1/settings/smtp', ['smtp_password' => 'from-the-app'])->assertOk();
        $this->assertSame('from-the-app', $this->smtpPassword());
        $this->assertNull(Setting::where('key', 'smtp_password')->value('previous_value'));
    }

    public function test_migration_forgets_previous_passwords(): void
    {
        Setting::where('key', 'smtp_password')->update(['previous_value' => 'old-password']);
        Setting::where('key', 'smtp_host')->update(['previous_value' => 'old.example.com']);

        $migration = require database_path('migrations/2026_12_09_200000_forget_previous_secret_values.php');
        $migration->up();

        $this->assertNull(Setting::where('key', 'smtp_password')->value('previous_value'));
        $this->assertSame('old.example.com', Setting::where('key', 'smtp_host')->value('previous_value'));
    }

    public function test_saving_with_empty_password_keeps_the_stored_one(): void
    {
        $token = $this->adminToken();

        $response = $this->withToken($token)->putJson('/api/settings', [
            'settings' => [
                // Changing the host would need the password again (see
                // AdminSecretsAndSvgTest), so change the sender name.
                ['key' => 'smtp_sender_name', 'value' => 'Erugo Mailer'],
                ['key' => 'smtp_password', 'value' => ''],
            ],
        ])->assertOk();

        $this->assertSame(self::SMTP_PASSWORD, $this->smtpPassword());
        $this->assertSame('Erugo Mailer', Setting::where('key', 'smtp_sender_name')->value('value'));
        $this->assertStringNotContainsString(self::SMTP_PASSWORD, $response->getContent());
    }

    public function test_saving_with_null_password_keeps_the_stored_one(): void
    {
        $token = $this->adminToken();

        $this->withToken($token)->putJson('/api/settings', [
            'settings' => [['key' => 'smtp_password', 'value' => null]],
        ])->assertOk();

        $this->assertSame(self::SMTP_PASSWORD, $this->smtpPassword());
    }

    public function test_a_new_password_replaces_the_stored_one(): void
    {
        $token = $this->adminToken();

        $response = $this->withToken($token)->putJson('/api/settings', [
            'settings' => [['key' => 'smtp_password', 'value' => 'brand-new']],
        ])->assertOk();

        $this->assertSame('brand-new', $this->smtpPassword());
        $this->assertStringNotContainsString('brand-new', $response->getContent());
    }

    public function test_password_is_cleared_only_when_asked(): void
    {
        $token = $this->adminToken();

        $this->withToken($token)->putJson('/api/settings', [
            'settings' => [['key' => 'smtp_password', 'value' => '', 'clear' => true]],
        ])->assertOk();

        $this->assertSame('', $this->smtpPassword());
    }

    public function test_auth_provider_index_does_not_send_client_secret(): void
    {
        $this->makeProvider();
        $token = $this->adminToken();

        $response = $this->withToken($token)->getJson('/api/auth-providers')->assertOk();

        $this->assertStringNotContainsString(self::CLIENT_SECRET, $response->getContent());
        $provider = $response->json('data.authProviders.0');
        $this->assertSame('', $provider['provider_config']['client_secret']);
        $this->assertSame('client-id', $provider['provider_config']['client_id']);
        $this->assertTrue($provider['secrets_set']['client_secret']);
    }

    public function test_auth_provider_save_with_empty_secret_keeps_the_stored_one(): void
    {
        $provider = $this->makeProvider();
        $token = $this->adminToken();

        $this->withToken($token)->putJson('/api/auth-providers/bulk-update', $this->providerPayload($provider, [
            'client_id' => 'changed-client-id',
            'client_secret' => '',
            'base_url' => 'https://sso.example.com',
        ]))->assertOk();

        $config = $provider->fresh()->provider_config;
        $this->assertSame(self::CLIENT_SECRET, $config->client_secret);
        $this->assertSame('changed-client-id', $config->client_id);
    }

    public function test_auth_provider_save_with_new_secret_replaces_it(): void
    {
        $provider = $this->makeProvider();
        $token = $this->adminToken();

        $this->withToken($token)->putJson('/api/auth-providers/bulk-update', $this->providerPayload($provider, [
            'client_id' => 'client-id',
            'client_secret' => 'rotated-secret',
            'base_url' => 'https://sso.example.com',
        ]))->assertOk();

        $this->assertSame('rotated-secret', $provider->fresh()->provider_config->client_secret);
    }

    public function test_new_auth_provider_still_requires_a_secret(): void
    {
        $token = $this->adminToken();

        $this->withToken($token)->putJson('/api/auth-providers/bulk-update', ['providers' => [[
            'name' => 'New SSO',
            'class' => 'OIDC',
            'enabled' => false,
            'uuid' => (string) Str::uuid(),
            'provider_config' => [
                'client_id' => 'client-id',
                'client_secret' => '',
                'base_url' => 'https://sso.example.com',
            ],
        ]]])->assertStatus(422);

        $this->assertSame(0, AuthProvider::count());
    }
}
