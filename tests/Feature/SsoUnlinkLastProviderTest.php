<?php

namespace Tests\Feature;

use App\Models\AuthProvider;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\CompletesAppSso;
use Tests\TestCase;

/**
 * Accounts made by SSO get a random password nobody knows. Unlinking their
 * only provider would lock them out, so it is refused until they have a
 * password of their own (issue #344).
 */
class SsoUnlinkLastProviderTest extends TestCase
{
    use RefreshDatabase;
    use CompletesAppSso;

    private const EMAIL = 'sso.user@example.com';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
        Queue::fake();
    }

    private function fresh(): static
    {
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();
        $this->app['tymon.jwt.auth']->unsetToken();

        return $this;
    }

    private function provider(string $name = 'Microsoft'): AuthProvider
    {
        $provider = new AuthProvider();
        $provider->name = $name;
        $provider->provider_class = 'Microsoft';
        $provider->provider_config = [
            'client_id' => 'cid',
            'client_secret' => 'secret',
            'tenant' => '11111111-2222-3333-4444-555555555555',
        ];
        $provider->enabled = true;
        $provider->allow_registration = true;
        $provider->uuid = (string) Str::uuid();
        $provider->trust_email = true;
        $provider->save();

        return $provider;
    }

    /**
     * Sign in through the app SSO flow as someone Erugo has never seen, so
     * the account is made by createUserFromProvider. Returns an access token.
     */
    private function signUpThroughSso(AuthProvider $provider): string
    {
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'ms-token']),
            'graph.microsoft.com/*' => Http::response([
                'id' => 'sso-object-id',
                'displayName' => 'Sso User',
                'mail' => self::EMAIL,
            ]),
        ]);

        $state = $this->fresh()->postJson('/api/app/v1/auth/external/initiate', [
            'provider_id' => $provider->id,
            'callback_scheme' => 'erugo',
        ])->assertOk()->json('data.state');

        $code = $this->appSsoCode($provider, $state, 'a-code');
        $response = $this->fresh()->postJson('/api/app/v1/auth/external/complete', [
            'code' => $code,
            'state' => $state,
        ])->assertOk();

        return $response->json('data.access_token');
    }

    private function link(User $user, AuthProvider $provider): void
    {
        $user->authProviders()->syncWithoutDetaching([
            $provider->id => ['provider_user_id' => 'id-' . $provider->id, 'provider_email' => $user->email],
        ]);
    }

    private function unlink(string $url, string $token)
    {
        return $this->fresh()->deleteJson($url, [], ['Authorization' => 'Bearer ' . $token]);
    }

    private function resetPassword(User $user, string $password): void
    {
        $this->fresh()->postJson('/api/auth/reset-password', [
            'email' => $user->email,
            'token' => Password::broker()->createToken($user),
            'password' => $password,
            'password_confirmation' => $password,
        ])->assertOk();
    }

    private function loginToken(User $user, string $password): string
    {
        return $this->fresh()->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => $password,
        ])->assertOk()->json('data.access_token');
    }

    public function test_sso_created_user_cannot_unlink_their_only_provider_in_the_app_api(): void
    {
        $provider = $this->provider();
        $token = $this->signUpThroughSso($provider);

        $user = User::where('email', self::EMAIL)->firstOrFail();
        $this->assertFalse($user->password_set);
        $this->assertSame(1, $user->authProviders()->count());

        $this->unlink("/api/app/v1/users/me/providers/{$provider->id}", $token)
            ->assertStatus(400)
            ->assertJsonPath('code', 'CANNOT_UNLINK_ONLY_AUTH');

        $this->assertSame(1, $user->authProviders()->count());
    }

    public function test_sso_created_user_cannot_unlink_their_only_provider_on_the_web(): void
    {
        $provider = $this->provider();
        $token = $this->signUpThroughSso($provider);
        $user = User::where('email', self::EMAIL)->firstOrFail();

        $this->unlink("/api/users/me/providers/{$provider->id}", $token)
            ->assertStatus(400)
            ->assertJsonPath('code', 'CANNOT_UNLINK_ONLY_AUTH');

        $this->assertSame(1, $user->authProviders()->count());
    }

    public function test_sso_created_user_can_unlink_one_of_two_providers(): void
    {
        $provider = $this->provider();
        $token = $this->signUpThroughSso($provider);
        $user = User::where('email', self::EMAIL)->firstOrFail();
        $second = $this->provider('Second');
        $this->link($user, $second);

        $this->unlink("/api/app/v1/users/me/providers/{$second->id}", $token)->assertOk();
        $this->unlink("/api/app/v1/users/me/providers/{$provider->id}", $token)->assertStatus(400);

        $this->assertSame(1, $user->authProviders()->count());
    }

    public function test_sso_created_user_can_unlink_after_resetting_their_password(): void
    {
        $provider = $this->provider();
        $this->signUpThroughSso($provider);
        $user = User::where('email', self::EMAIL)->firstOrFail();

        $this->resetPassword($user, 'my-own-password-1');
        $this->assertTrue($user->fresh()->password_set);

        $token = $this->loginToken($user, 'my-own-password-1');
        $this->unlink("/api/users/me/providers/{$provider->id}", $token)->assertOk();

        $this->assertSame(0, $user->authProviders()->count());
    }

    public function test_user_who_chose_a_password_can_still_unlink_their_only_provider(): void
    {
        $provider = $this->provider();
        $user = User::createAccount([
            'name' => 'Password User',
            'email' => 'password.user@example.com',
            'password' => 'chosen-password-1',
        ], ['active' => true]);
        $this->assertTrue($user->fresh()->password_set);
        $this->link($user, $provider);

        $token = $this->loginToken($user, 'chosen-password-1');
        $this->unlink("/api/users/me/providers/{$provider->id}", $token)->assertOk();
    }

    public function test_forced_reset_blocks_unlinking_until_the_user_sets_a_password(): void
    {
        $provider = $this->provider();
        $admin = User::createAccount([
            'name' => 'Admin',
            'email' => 'admin.344@example.com',
            'password' => 'admin-password-1',
        ], ['active' => true, 'admin' => true]);
        $user = User::createAccount([
            'name' => 'Reset User',
            'email' => 'reset.user@example.com',
            'password' => 'chosen-password-1',
        ], ['active' => true]);
        $this->link($user, $provider);

        $adminToken = $this->loginToken($admin, 'admin-password-1');
        $this->fresh()->postJson("/api/users/{$user->id}/force-reset-password", [], [
            'Authorization' => 'Bearer ' . $adminToken,
        ])->assertOk();

        $user->refresh();
        $this->assertFalse($user->password_set);

        // Still false after a second forced reset, when the flag doesn't change.
        $user->setRandomPassword();
        $user->save();
        $this->assertFalse($user->fresh()->password_set);

        $this->resetPassword($user, 'my-own-password-2');
        $this->assertTrue($user->fresh()->password_set);
    }

    public function test_migration_marks_existing_sso_created_accounts(): void
    {
        $provider = $this->provider();
        $migration = require database_path('migrations/2026_12_07_000001_add_password_set_to_users_table.php');
        $migration->down();

        $make = function (string $email, string $linkedAt, int $tokenVersion) use ($provider): int {
            $id = DB::table('users')->insertGetId([
                'name' => $email,
                'email' => $email,
                'password' => 'x',
                'token_version' => $tokenVersion,
                'created_at' => '2026-01-01 10:00:00',
                'updated_at' => '2026-01-01 10:00:00',
            ]);
            DB::table('user_auth_provider')->insert([
                'user_id' => $id,
                'auth_provider_id' => $provider->id,
                'provider_user_id' => $email,
                'created_at' => $linkedAt,
                'updated_at' => $linkedAt,
            ]);

            return $id;
        };

        $madeBySso = $make('made-by-sso@example.com', '2026-01-01 10:00:02', 0);
        $linkedLater = $make('linked-later@example.com', '2026-03-01 09:00:00', 0);
        $resetSince = $make('reset-since@example.com', '2026-01-01 10:00:02', 1);
        $noLink = DB::table('users')->insertGetId([
            'name' => 'No Link', 'email' => 'no-link@example.com', 'password' => 'x',
            'created_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-01-01 10:00:00',
        ]);

        $migration->up();

        $flag = fn (int $id) => (bool) DB::table('users')->where('id', $id)->value('password_set');
        $this->assertFalse($flag($madeBySso));
        $this->assertTrue($flag($linkedLater));
        $this->assertTrue($flag($resetSince));
        $this->assertTrue($flag($noLink));
    }
}
