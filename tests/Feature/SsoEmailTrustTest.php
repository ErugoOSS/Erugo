<?php

namespace Tests\Feature;

use App\AuthProviders\AuthProviderUser;
use App\Models\AuthProvider;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CompletesAppSso;
use Tests\TestCase;

/**
 * With trust_email on, an SSO login is matched to an Erugo account by email.
 * That's only safe when the provider has checked the email, and only for
 * accounts whose email hasn't been changed without being proven.
 */
class SsoEmailTrustTest extends TestCase
{
    use RefreshDatabase;
    use CompletesAppSso;

    private const VICTIM = 'admin@victim.example';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
        Queue::fake();
    }

    private function microsoftProvider(string $tenant, bool $enabled = true): AuthProvider
    {
        $provider = new AuthProvider();
        $provider->name = 'Microsoft';
        $provider->provider_class = 'Microsoft';
        $provider->provider_config = ['client_id' => 'cid', 'client_secret' => 'secret', 'tenant' => $tenant];
        $provider->enabled = $enabled;
        $provider->allow_registration = false;
        $provider->uuid = (string) Str::uuid();
        $provider->trust_email = true;
        $provider->save();

        return $provider;
    }

    private function victim(array $attributes = []): User
    {
        $user = User::createAccount([
            'name' => 'Victim Admin',
            'email' => self::VICTIM,
            'password' => 'password',
        ], ['active' => true, 'admin' => true]);

        $user->forceFill($attributes)->save();

        return $user;
    }

    /**
     * Sign in through the app SSO flow as a Microsoft user whose mail is
     * VICTIM, the way an attacker with their own tenant would.
     */
    private function signInAsMicrosoftUserClaimingVictimEmail(AuthProvider $provider)
    {
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'ms-token']),
            'graph.microsoft.com/*' => Http::response([
                'id' => 'attacker-object-id',
                'displayName' => 'Attacker',
                'mail' => self::VICTIM,
            ]),
        ]);

        $state = $this->postJson('/api/app/v1/auth/external/initiate', [
            'provider_id' => $provider->id,
            'callback_scheme' => 'erugo',
        ])->assertOk()->json('data.state');

        return $this->postJson('/api/app/v1/auth/external/complete', [
            'code' => $this->appSsoCode($provider, $state, 'attacker-code'),
            'state' => $state,
        ]);
    }

    public static function verifiedValues(): array
    {
        return [
            'true' => [true, true],
            'text true' => ['true', true],
            'false' => [false, false],
            'text false' => ['false', false],
            'empty' => ['', false],
            'null' => [null, false],
        ];
    }

    #[DataProvider('verifiedValues')]
    public function test_only_a_real_yes_counts_as_verified(mixed $value, bool $expected): void
    {
        $user = new AuthProviderUser([
            'sub' => '1', 'name' => 'n', 'email' => 'e@example.com', 'avatar' => null, 'verified' => $value ?? false,
        ]);
        $user->verified = $value;

        $this->assertSame($expected, $user->hasVerifiedEmail());
    }

    public function test_multi_tenant_microsoft_email_does_not_sign_in_as_the_matching_account(): void
    {
        $this->victim();

        $this->signInAsMicrosoftUserClaimingVictimEmail($this->microsoftProvider('common'))
            ->assertStatus(404)
            ->assertJsonPath('code', 'AUTH_ACCOUNT_NOT_FOUND');
    }

    public function test_single_tenant_microsoft_email_still_signs_in(): void
    {
        $victim = $this->victim();

        $response = $this->signInAsMicrosoftUserClaimingVictimEmail($this->microsoftProvider('11111111-2222-3333-4444-555555555555'))
            ->assertOk();

        $this->assertNotEmpty($response->json('data.access_token'));
        $this->assertSame($victim->id, $response->json('data.user.id'));
    }

    public function test_an_unconfirmed_email_is_not_matched(): void
    {
        $this->victim(['email_unconfirmed' => true]);

        $this->signInAsMicrosoftUserClaimingVictimEmail($this->microsoftProvider('11111111-2222-3333-4444-555555555555'))
            ->assertStatus(404)
            ->assertJsonPath('code', 'AUTH_ACCOUNT_NOT_FOUND');
    }

    public function test_disabled_provider_cannot_start_a_web_login(): void
    {
        $provider = $this->microsoftProvider('common', enabled: false);

        $location = $this->get("/auth/provider/{$provider->id}/login")->assertRedirect()->headers->get('Location');

        $this->assertStringNotContainsString('login.microsoftonline.com', $location);
    }

    public function test_disabled_provider_callback_is_refused(): void
    {
        $provider = $this->microsoftProvider('common', enabled: false);

        $location = $this->get("/auth/provider/{$provider->uuid}/callback?code=c&state=s")
            ->assertRedirect()
            ->headers->get('Location');

        // Sent home with an error, not on into the sign-in flow.
        $this->assertSame(rtrim(url('/'), '/'), rtrim($location, '/'));
    }
}
