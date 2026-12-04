<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserPasskey;
use App\Services\Totp;
use App\Services\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Password;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * Two-factor authentication: setting it up, signing in with it on the web and
 * in the app, and every other way of getting a session refusing to skip it.
 *
 * Several tests come from erugo-security by moutonnoireu:
 * https://github.com/moutonnoireu/erugo-security
 */
class TwoFactorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
    }

    private function makeUser(string $email = 'user@example.com', array $flags = []): User
    {
        return User::createAccount([
            'name' => 'Test User',
            'email' => $email,
            'password' => 'password',
        ], $flags + ['active' => true]);
    }

    /** A clean guard for each request, as a real request would have. */
    private function forgetAuth(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();
        $this->app['tymon.jwt.auth']->unsetToken();
    }

    private function bearer(User $user): array
    {
        $this->forgetAuth();

        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user->fresh())];
    }

    /** Turn on the authenticator app through the API. Returns [secret, recovery codes]. */
    private function enableTotp(User $user): array
    {
        $setup = $this->postJson('/api/users/me/two-factor/totp/setup', ['password' => 'password'], $this->bearer($user))
            ->assertOk()->json('data');
        $this->assertStringStartsWith('otpauth://totp/', $setup['otpauth_uri']);

        // A code from the previous step, so the current one is still free for sign-in.
        $codes = $this->postJson('/api/users/me/two-factor/totp/confirm', [
            'code' => Totp::codeAt($setup['secret'], Totp::timestep() - 1),
        ], $this->bearer($user))
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.recovery_codes_remaining', TwoFactor::RECOVERY_CODE_COUNT)
            ->json('data.recovery_codes');

        return [$setup['secret'], $codes];
    }

    private function startLogin(User $user, string $url = '/api/auth/login'): string
    {
        $this->forgetAuth();

        return $this->postJson($url, ['email' => $user->email, 'password' => 'password'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'TWO_FACTOR_REQUIRED')
            ->assertJsonMissingPath('data.access_token')
            ->assertCookieMissing('refresh_token')
            ->json('data.two_factor_token');
    }

    private function answer(string $token, string $method, string $code, string $url = '/api/auth/two-factor')
    {
        $this->forgetAuth();

        return $this->postJson($url, ['two_factor_token' => $token, 'method' => $method, 'code' => $code]);
    }

    // ----- setting it up -----------------------------------------------------

    public function test_login_without_two_factor_is_unchanged(): void
    {
        $user = $this->makeUser();

        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])
            ->assertOk()
            ->assertJsonStructure(['data' => ['access_token']]);
    }

    public function test_setup_needs_the_current_password(): void
    {
        $user = $this->makeUser();

        $this->postJson('/api/users/me/two-factor/totp/setup', ['password' => 'wrong'], $this->bearer($user))
            ->assertStatus(422)->assertJsonPath('code', 'INVALID_PASSWORD');
        $this->postJson('/api/users/me/two-factor/passkeys/options', [], $this->bearer($user))
            ->assertStatus(422)->assertJsonPath('code', 'INVALID_PASSWORD');
    }

    public function test_setup_rejects_a_wrong_code(): void
    {
        $user = $this->makeUser();
        $this->postJson('/api/users/me/two-factor/totp/setup', ['password' => 'password'], $this->bearer($user))->assertOk();

        $this->postJson('/api/users/me/two-factor/totp/confirm', ['code' => '000000'], $this->bearer($user))
            ->assertStatus(422);

        $this->assertNull($user->fresh()->totp_enabled_at);
    }

    public function test_secrets_are_encrypted_and_never_returned(): void
    {
        $user = $this->makeUser();
        [$secret, $codes] = $this->enableTotp($user);

        $this->assertCount(TwoFactor::RECOVERY_CODE_COUNT, $codes);
        $raw = $user->fresh()->getRawOriginal('totp_secret');
        $this->assertNotSame($secret, $raw);
        $this->assertStringNotContainsString($codes[0], (string) $user->fresh()->getRawOriginal('two_factor_recovery_codes'));

        $me = $this->getJson('/api/users/me', $this->bearer($user))->assertOk()->getContent();
        $this->assertStringNotContainsString($secret, $me);
        $this->assertStringNotContainsString('totp_secret', $me);
        $this->assertStringNotContainsString('two_factor_recovery_codes', $me);
    }

    // ----- signing in ----------------------------------------------------------

    public function test_web_sign_in_with_authenticator_code(): void
    {
        $user = $this->makeUser();
        [$secret] = $this->enableTotp($user);

        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'nope'])->assertStatus(401);

        $token = $this->startLogin($user);
        $code = Totp::codeAt($secret, Totp::timestep());

        $this->answer($token, 'totp', $code)
            ->assertOk()
            ->assertJsonStructure(['data' => ['access_token']])
            ->assertCookie('refresh_token');

        // The challenge can only be used once.
        $this->answer($token, 'totp', $code)->assertStatus(422)->assertJsonPath('code', 'TWO_FACTOR_EXPIRED');

        // And the same code can't be used again on a new sign-in.
        $this->answer($this->startLogin($user), 'totp', $code)
            ->assertStatus(422)->assertJsonPath('code', 'TWO_FACTOR_INVALID_CODE');
    }

    public function test_recovery_codes_work_once(): void
    {
        $user = $this->makeUser();
        [, $codes] = $this->enableTotp($user);

        $this->answer($this->startLogin($user), 'recovery', strtoupper($codes[0]))->assertOk();
        $this->answer($this->startLogin($user), 'recovery', $codes[0])->assertStatus(422);

        $this->assertSame(TwoFactor::RECOVERY_CODE_COUNT - 1, app(TwoFactor::class)->remainingRecoveryCodes($user->fresh()));
    }

    public function test_a_challenge_is_dropped_after_too_many_wrong_codes(): void
    {
        $user = $this->makeUser();
        [$secret] = $this->enableTotp($user);
        $token = $this->startLogin($user);

        for ($i = 0; $i < TwoFactor::MAX_CHALLENGE_ATTEMPTS; $i++) {
            $this->answer($token, 'totp', '000000')->assertStatus(422);
        }

        $this->answer($token, 'totp', Totp::codeAt($secret, Totp::timestep()))
            ->assertStatus(422)->assertJsonPath('code', 'TWO_FACTOR_EXPIRED');
    }

    public function test_wrong_codes_are_limited_per_user_across_challenges(): void
    {
        $user = $this->makeUser();
        [$secret] = $this->enableTotp($user);

        // Spread over new challenges, which only need the password. They're
        // made directly, because the login limit would step in first here.
        $twoFactor = app(TwoFactor::class);
        for ($i = 0; $i < TwoFactor::FAILURES_PER_15_MINUTES; $i++) {
            $this->answer($twoFactor->createChallenge($user->fresh()), 'totp', '000000')->assertStatus(422);
        }

        $this->answer($twoFactor->createChallenge($user->fresh()), 'totp', Totp::codeAt($secret, Totp::timestep()))
            ->assertStatus(429)->assertJsonPath('code', 'TWO_FACTOR_LOCKED');
    }

    public function test_a_password_change_ends_an_open_challenge(): void
    {
        $user = $this->makeUser();
        [$secret] = $this->enableTotp($user);
        $token = $this->startLogin($user);

        $user->fresh()->revokeTokens();

        $this->answer($token, 'totp', Totp::codeAt($secret, Totp::timestep()))
            ->assertStatus(422)->assertJsonPath('code', 'TWO_FACTOR_EXPIRED');
    }

    public function test_disabled_account_cannot_finish_sign_in(): void
    {
        $user = $this->makeUser();
        [$secret] = $this->enableTotp($user);
        $token = $this->startLogin($user);

        $user->forceFill(['active' => false])->save();

        $this->answer($token, 'totp', Totp::codeAt($secret, Totp::timestep()))->assertStatus(422);
    }

    public function test_app_sign_in_with_authenticator_code(): void
    {
        $user = $this->makeUser();
        [$secret] = $this->enableTotp($user);

        $token = $this->startLogin($user, '/api/app/v1/auth/login');

        $response = $this->answer($token, 'totp', Totp::codeAt($secret, Totp::timestep()), '/api/app/v1/auth/two-factor')
            ->assertOk()
            ->assertJsonStructure(['data' => ['access_token', 'refresh_token']]);

        // The refresh token keeps working without asking again.
        $this->forgetAuth();
        $this->postJson('/api/app/v1/auth/refresh', ['refresh_token' => $response->json('data.refresh_token')])
            ->assertOk()
            ->assertJsonStructure(['data' => ['access_token']]);
    }

    public function test_web_refresh_after_two_factor_sign_in(): void
    {
        $user = $this->makeUser();
        [$secret] = $this->enableTotp($user);

        $cookie = $this->answer($this->startLogin($user), 'totp', Totp::codeAt($secret, Totp::timestep()))
            ->assertOk()->getCookie('refresh_token', false)->getValue();

        $this->forgetAuth();
        $this->withCredentials()->withUnencryptedCookie('refresh_token', $cookie)
            ->postJson('/api/auth/refresh')
            ->assertOk()
            ->assertJsonStructure(['data' => ['access_token']]);
    }

    // ----- password reset doesn't skip it -------------------------------------

    public function test_web_password_reset_asks_for_the_second_factor(): void
    {
        $user = $this->makeUser();
        [$secret] = $this->enableTotp($user);

        $this->forgetAuth();
        $token = $this->postJson('/api/auth/reset-password', [
            'token' => Password::createToken($user->fresh()),
            'email' => $user->email,
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'TWO_FACTOR_REQUIRED')
            ->assertCookieMissing('refresh_token')
            ->json('data.two_factor_token');

        $this->answer($token, 'totp', Totp::codeAt($secret, Totp::timestep()))
            ->assertOk()
            ->assertCookie('refresh_token');
    }

    public function test_app_password_reset_asks_for_the_second_factor(): void
    {
        $user = $this->makeUser();
        $this->enableTotp($user);

        $this->forgetAuth();
        $this->postJson('/api/app/v1/auth/reset-password', [
            'token' => Password::createToken($user->fresh()),
            'email' => $user->email,
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'TWO_FACTOR_REQUIRED')
            ->assertJsonMissingPath('data.access_token')
            ->assertJsonMissingPath('data.refresh_token');
    }

    public function test_passkey_only_account_is_asked_for_the_second_factor(): void
    {
        $user = $this->makeUser();
        $passkey = new UserPasskey(['name' => 'Laptop']);
        $passkey->user_id = $user->id;
        $passkey->credential_id = 'abc';
        $passkey->credential_source = '{}';
        $passkey->save();

        $this->forgetAuth();
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'TWO_FACTOR_REQUIRED')
            ->assertJsonPath('data.methods', ['passkey']);
    }

    // ----- turning it off -----------------------------------------------------

    public function test_turning_it_off_needs_the_password(): void
    {
        $user = $this->makeUser();
        $this->enableTotp($user);

        $this->deleteJson('/api/users/me/two-factor/totp', ['password' => 'wrong'], $this->bearer($user))
            ->assertStatus(422);
        $this->assertNotNull($user->fresh()->totp_enabled_at);

        $this->deleteJson('/api/users/me/two-factor/totp', ['password' => 'password'], $this->bearer($user))
            ->assertOk()
            ->assertJsonPath('data.enabled', false);

        $fresh = $user->fresh();
        $this->assertNull($fresh->totp_secret);
        $this->assertNull($fresh->two_factor_recovery_codes);

        $this->forgetAuth();
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk();
    }

    public function test_new_recovery_codes_replace_the_old_ones(): void
    {
        $user = $this->makeUser();
        [, $old] = $this->enableTotp($user);

        $new = $this->postJson('/api/users/me/two-factor/recovery-codes', ['password' => 'password'], $this->bearer($user))
            ->assertOk()->json('data.recovery_codes');

        $this->assertCount(TwoFactor::RECOVERY_CODE_COUNT, $new);
        $this->answer($this->startLogin($user), 'recovery', $old[0])->assertStatus(422);
        $this->answer($this->startLogin($user), 'recovery', $new[0])->assertOk();
    }

    public function test_admin_can_reset_two_factor(): void
    {
        $admin = $this->makeUser('admin@example.com', ['admin' => true]);
        $user = $this->makeUser();
        $this->enableTotp($user);

        $listed = collect($this->getJson('/api/users', $this->bearer($admin))->assertOk()->json('data.users'))
            ->firstWhere('id', $user->id);
        $this->assertTrue($listed['two_factor_enabled']);

        $this->deleteJson("/api/users/{$user->id}/two-factor", [], $this->bearer($user))->assertStatus(403);
        $this->deleteJson("/api/users/{$user->id}/two-factor", [], $this->bearer($admin))->assertOk();

        $this->assertNull($user->fresh()->totp_enabled_at);
        $this->forgetAuth();
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk();
    }

    public function test_reset_command(): void
    {
        $user = $this->makeUser();
        $this->enableTotp($user);

        $this->artisan('reset-two-factor', ['email' => 'USER@example.com'])->assertExitCode(0);

        $this->assertNull($user->fresh()->totp_enabled_at);
    }

    public function test_guests_cannot_set_it_up(): void
    {
        $guest = $this->makeUser('guest@example.com', ['is_guest' => true]);

        $this->postJson('/api/users/me/two-factor/totp/setup', ['password' => 'password'], $this->bearer($guest))
            ->assertStatus(422)->assertJsonPath('code', 'TWO_FACTOR_NOT_AVAILABLE');
    }

    public function test_passkey_registration_options(): void
    {
        $user = $this->makeUser();

        $options = $this->postJson('/api/users/me/two-factor/passkeys/options', ['password' => 'password'], $this->bearer($user))
            ->assertOk()->json('data.options');

        $this->assertSame('localhost', $options['rp']['id']);
        $this->assertNotEmpty($options['challenge']);
    }
}
