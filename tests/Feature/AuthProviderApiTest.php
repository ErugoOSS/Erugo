<?php

namespace Tests\Feature;

use App\Models\AuthProvider;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The admin UI saves each auth provider on its own: POST to add one, PUT to
 * change one. Both must keep secrets out of responses and keep a stored secret when none is sent.
 */
class AuthProviderApiTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_SECRET = 'client-secret-do-not-leak';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
    }

    private function token(bool $admin = true): string
    {
        $email = $admin ? 'admin@example.com' : 'user@example.com';

        User::createAccount([
            'name' => 'Someone',
            'email' => $email,
            'password' => 'password',
        ], ['active' => true, 'admin' => $admin]);

        return $this->postJson('/api/auth/login', [
            'email' => $email,
            'password' => 'password',
        ])->assertOk()->json('data.access_token');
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
        $provider->allow_registration = true;
        $provider->uuid = (string) Str::uuid();
        $provider->save();

        return $provider;
    }

    private function oidcPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Company SSO',
            'class' => 'OIDC',
            'enabled' => true,
            'allow_registration' => false,
            'uuid' => (string) Str::uuid(),
            'provider_config' => [
                'client_id' => 'client-id',
                'client_secret' => self::CLIENT_SECRET,
                'base_url' => 'https://sso.example.com',
            ],
        ], $overrides);
    }

    public function test_an_admin_can_add_a_provider(): void
    {
        $payload = $this->oidcPayload(['allow_registration' => true]);

        $response = $this->withToken($this->token())
            ->postJson('/api/auth-providers', $payload)
            ->assertStatus(201);

        $provider = AuthProvider::sole();
        $this->assertSame('Company SSO', $provider->name);
        $this->assertSame('OIDC', $provider->provider_class);
        $this->assertTrue($provider->enabled);
        $this->assertTrue($provider->allow_registration);
        $this->assertSame($payload['uuid'], $provider->uuid);
        $this->assertSame(self::CLIENT_SECRET, $provider->provider_config->client_secret);

        // It comes back the way the list has it, without the secret.
        $this->assertStringNotContainsString(self::CLIENT_SECRET, $response->getContent());
        $sent = $response->json('data.authProvider');
        $this->assertSame($provider->id, $sent['id']);
        $this->assertSame('OpenID Connect', $sent['provider_name']);
        $this->assertSame('', $sent['provider_config']['client_secret']);
        $this->assertTrue($sent['secrets_set']['client_secret']);
        $this->assertStringEndsWith('/auth/provider/' . $payload['uuid'] . '/callback', $sent['callback_url']);
    }

    public function test_a_provider_added_without_a_uuid_gets_one(): void
    {
        $payload = $this->oidcPayload();
        unset($payload['uuid']);

        $this->withToken($this->token())->postJson('/api/auth-providers', $payload)->assertStatus(201);

        $this->assertTrue(Str::isUuid(AuthProvider::sole()->uuid));
    }

    public function test_a_new_provider_starts_disabled_unless_asked(): void
    {
        $payload = $this->oidcPayload();
        unset($payload['enabled'], $payload['allow_registration']);

        $this->withToken($this->token())->postJson('/api/auth-providers', $payload)->assertStatus(201);

        $provider = AuthProvider::sole();
        $this->assertFalse($provider->enabled);
        $this->assertFalse($provider->allow_registration);
    }

    public function test_adding_reports_each_wrong_field_by_name(): void
    {
        $response = $this->withToken($this->token())->postJson('/api/auth-providers', $this->oidcPayload([
            'name' => '',
            'uuid' => 'not-a-uuid',
            'provider_config' => ['client_id' => '', 'client_secret' => '', 'base_url' => 'not a url'],
        ]))->assertStatus(422);

        $errors = $response->json('data.errors');
        $this->assertSame(
            ['name', 'provider_config.base_url', 'provider_config.client_id', 'provider_config.client_secret', 'uuid'],
            collect($errors)->keys()->sort()->values()->all()
        );
        $this->assertSame(0, AuthProvider::count());
    }

    public function test_adding_needs_a_kind_of_provider_that_exists(): void
    {
        $token = $this->token();

        // "Base" is the class the real providers extend. It can't sign anyone in.
        foreach (['Nope', 'Base', '../OIDC', ''] as $class) {
            $response = $this->withToken($token)
                ->postJson('/api/auth-providers', $this->oidcPayload(['class' => $class]))
                ->assertStatus(422);

            $this->assertArrayHasKey('class', $response->json('data.errors'));
        }

        $this->assertSame(0, AuthProvider::count());
    }

    public function test_two_providers_cannot_share_a_uuid(): void
    {
        $existing = $this->makeProvider();

        $response = $this->withToken($this->token())
            ->postJson('/api/auth-providers', $this->oidcPayload(['uuid' => $existing->uuid]))
            ->assertStatus(422);

        $this->assertArrayHasKey('uuid', $response->json('data.errors'));
        $this->assertSame(1, AuthProvider::count());
    }

    public function test_config_fields_the_provider_does_not_have_are_dropped(): void
    {
        $payload = $this->oidcPayload();
        $payload['provider_config']['something_else'] = 'x';

        $this->withToken($this->token())->postJson('/api/auth-providers', $payload)->assertStatus(201);

        $this->assertSame(
            ['client_id', 'client_secret', 'base_url'],
            array_keys((array) AuthProvider::sole()->provider_config)
        );
    }

    public function test_an_admin_can_change_a_provider(): void
    {
        $provider = $this->makeProvider();

        $response = $this->withToken($this->token())->putJson('/api/auth-providers/' . $provider->id, [
            'name' => 'Renamed',
            'enabled' => false,
            'allow_registration' => false,
            'provider_config' => [
                'client_id' => 'changed-client-id',
                'client_secret' => '',
                'base_url' => 'https://sso.example.com',
            ],
        ])->assertOk();

        $provider->refresh();
        $this->assertSame('Renamed', $provider->name);
        $this->assertFalse($provider->enabled);
        $this->assertFalse($provider->allow_registration);
        $this->assertSame('changed-client-id', $provider->provider_config->client_id);
        // Left empty, so the stored secret stays.
        $this->assertSame(self::CLIENT_SECRET, $provider->provider_config->client_secret);

        $this->assertStringNotContainsString(self::CLIENT_SECRET, $response->getContent());
        $this->assertFalse($response->json('data.authProvider.enabled'));
        $this->assertTrue($response->json('data.authProvider.secrets_set.client_secret'));
    }

    public function test_a_new_secret_replaces_the_stored_one(): void
    {
        $provider = $this->makeProvider();

        $response = $this->withToken($this->token())->putJson('/api/auth-providers/' . $provider->id, [
            'name' => $provider->name,
            'provider_config' => [
                'client_id' => 'client-id',
                'client_secret' => 'rotated-secret',
                'base_url' => 'https://sso.example.com',
            ],
        ])->assertOk();

        $this->assertSame('rotated-secret', $provider->fresh()->provider_config->client_secret);
        $this->assertStringNotContainsString('rotated-secret', $response->getContent());
    }

    public function test_changing_the_base_url_needs_the_secret_again(): void
    {
        $provider = $this->makeProvider();

        $response = $this->withToken($this->token())->putJson('/api/auth-providers/' . $provider->id, [
            'name' => $provider->name,
            'provider_config' => [
                'client_id' => 'client-id',
                'client_secret' => '',
                'base_url' => 'https://attacker.example',
            ],
        ])->assertStatus(422);

        $this->assertSame(['provider_config.client_secret'], array_keys($response->json('data.errors')));
        // It says why, not only that the field is required.
        $this->assertStringContainsString('base URL', $response->json('data.errors')['provider_config.client_secret'][0]);

        $config = $provider->fresh()->provider_config;
        $this->assertSame('https://sso.example.com', $config->base_url);
        $this->assertSame(self::CLIENT_SECRET, $config->client_secret);
    }

    public function test_changing_leaves_the_kind_uuid_and_unsent_switches_alone(): void
    {
        $provider = $this->makeProvider();
        $uuid = $provider->uuid;

        $this->withToken($this->token())->putJson('/api/auth-providers/' . $provider->id, [
            'name' => 'Renamed',
            'class' => 'Google',
            'uuid' => (string) Str::uuid(),
            'provider_config' => [
                'client_id' => 'client-id',
                'client_secret' => '',
                'base_url' => 'https://sso.example.com',
            ],
        ])->assertOk();

        $provider->refresh();
        $this->assertSame('OIDC', $provider->provider_class);
        $this->assertSame($uuid, $provider->uuid);
        $this->assertTrue($provider->enabled);
        $this->assertTrue($provider->allow_registration);
    }

    public function test_changing_reports_each_wrong_field_by_name(): void
    {
        $provider = $this->makeProvider();

        $response = $this->withToken($this->token())->putJson('/api/auth-providers/' . $provider->id, [
            'name' => '',
            'provider_config' => ['client_id' => '', 'client_secret' => '', 'base_url' => 'https://sso.example.com'],
        ])->assertStatus(422);

        $this->assertSame(
            ['name', 'provider_config.client_id'],
            collect($response->json('data.errors'))->keys()->sort()->values()->all()
        );
        $this->assertSame('Company SSO', $provider->fresh()->name);
    }

    public function test_changing_a_provider_that_is_not_there_is_a_404(): void
    {
        $this->withToken($this->token())
            ->putJson('/api/auth-providers/999', $this->oidcPayload())
            ->assertStatus(404);
    }

    public function test_the_list_of_kinds_says_which_fields_are_secret(): void
    {
        $types = $this->withToken($this->token())
            ->getJson('/api/auth-providers/available-types')
            ->assertOk()
            ->json('data.providers');

        $oidc = collect($types)->firstWhere('class', 'OIDC');
        $this->assertSame(['client_secret'], $oidc['secret_keys']);
        $this->assertSame(['client_id', 'client_secret', 'base_url'], array_keys($oidc['provider_config']));
        $this->assertNotContains('Base', collect($types)->pluck('class')->all());
    }

    public function test_only_admins_can_add_or_change_providers(): void
    {
        $provider = $this->makeProvider();
        $token = $this->token(admin: false);

        $this->withToken($token)->postJson('/api/auth-providers', $this->oidcPayload())->assertStatus(403);
        $this->withToken($token)->putJson('/api/auth-providers/' . $provider->id, ['name' => 'Mine now'])
            ->assertStatus(403);

        $this->assertSame(1, AuthProvider::count());
        $this->assertSame('Company SSO', $provider->fresh()->name);
    }

    public function test_a_config_value_that_is_not_text_is_refused(): void
    {
        $provider = $this->makeProvider();
        $token = $this->token();

        $this->withToken($token)->putJson('/api/auth-providers/' . $provider->id, [
            'name' => 'Company SSO',
            'provider_config' => ['client_id' => 'client-id', 'base_url' => ['https://evil.example']],
        ])->assertStatus(422)->assertJsonStructure(['data' => ['errors' => ['provider_config.base_url']]]);

        $this->withToken($token)->postJson('/api/auth-providers', $this->oidcPayload([
            'provider_config' => ['client_id' => ['x'], 'client_secret' => 's', 'base_url' => 'https://sso.example.com'],
        ]))->assertStatus(422);

        $this->assertSame(self::CLIENT_SECRET, $provider->fresh()->provider_config->client_secret);
    }

    public function test_a_uuid_already_in_use_is_refused_whatever_its_case(): void
    {
        $provider = $this->makeProvider();

        $this->withToken($this->token())
            ->postJson('/api/auth-providers', $this->oidcPayload(['uuid' => strtoupper($provider->uuid)]))
            ->assertStatus(422)
            ->assertJsonStructure(['data' => ['errors' => ['uuid']]]);
    }
}
