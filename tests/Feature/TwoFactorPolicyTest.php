<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Models\UserPasskey;
use App\Services\SettingsService;
use App\Services\Totp;
use App\Services\TwoFactor;
use App\Support\AuthTokens;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Password;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * The admin policy that requires two-factor authentication for admins or for
 * everyone (mfa_required_for), and the setup screen it sends people to.
 */
class TwoFactorPolicyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
    }

    private function setPolicy(string $policy): void
    {
        Setting::where('key', TwoFactor::SETTING_REQUIRED_FOR)->update(['value' => $policy]);
        app(SettingsService::class)->clearCache();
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

    private function login(User $user, string $url = '/api/auth/login')
    {
        $this->forgetAuth();

        return $this->postJson($url, ['email' => $user->email, 'password' => 'password']);
    }

    /** Sign in and get a setup token, checking no session came with it. */
    private function setupToken(User $user): string
    {
        return $this->login($user)
            ->assertStatus(403)
            ->assertJsonPath('code', 'TWO_FACTOR_SETUP_REQUIRED')
            ->assertJsonPath('data.expires_in', TwoFactor::SETUP_TTL)
            ->assertJsonMissingPath('data.access_token')
            ->assertCookieMissing('refresh_token')
            ->json('data.setup_token');
    }

    private function send(string $url, array $body = [])
    {
        $this->forgetAuth();

        return $this->postJson($url, $body);
    }

    private function addPasskey(User $user, string $credentialId = 'abc'): UserPasskey
    {
        $passkey = new UserPasskey(['name' => 'Laptop']);
        $passkey->user_id = $user->id;
        $passkey->credential_id = $credentialId;
        $passkey->credential_source = '{}';
        $passkey->save();

        return $passkey;
    }

    private function enableTotp(User $user): string
    {
        $secret = $this->postJson('/api/users/me/two-factor/totp/setup', ['password' => 'password'], $this->bearer($user))
            ->assertOk()->json('data.secret');
        $this->postJson('/api/users/me/two-factor/totp/confirm', [
            'code' => Totp::codeAt($secret, Totp::timestep() - 1),
        ], $this->bearer($user))->assertOk();

        return $secret;
    }

    private function webRefresh(string $cookie)
    {
        $this->forgetAuth();

        return $this->withCredentials()->withUnencryptedCookie('refresh_token', $cookie)->postJson('/api/auth/refresh');
    }

    // ----- the setting -------------------------------------------------------

    public function test_the_setting_defaults_to_none(): void
    {
        $this->assertSame('none', Setting::where('key', 'mfa_required_for')->value('value'));
        $this->assertSame('system.security', Setting::where('key', 'mfa_required_for')->value('group'));

        $this->login($this->makeUser())->assertOk();
    }

    public function test_the_migration_keeps_a_choice_made_on_the_community_fork(): void
    {
        $this->setPolicy('everyone');

        $migration = require database_path('migrations/2026_12_04_000001_add_two_factor_policy_setting.php');
        $migration->up();

        $this->assertSame('everyone', Setting::where('key', 'mfa_required_for')->value('value'));
        $this->assertSame(1, Setting::where('key', 'mfa_required_for')->count());
    }

    public function test_admins_can_save_the_policy_and_only_known_values(): void
    {
        $admin = $this->makeUser('admin@example.com', ['admin' => true]);

        $this->putJson('/api/settings', ['settings' => [['key' => 'mfa_required_for', 'value' => 'sometimes']]], $this->bearer($admin))
            ->assertStatus(422);
        $this->assertSame('none', Setting::where('key', 'mfa_required_for')->value('value'));

        $this->putJson('/api/settings', ['settings' => [['key' => 'mfa_required_for', 'value' => 'admins']]], $this->bearer($admin))
            ->assertOk();
        $this->assertSame('admins', app(TwoFactor::class)->policy());

        $user = $this->makeUser();
        $this->putJson('/api/settings', ['settings' => [['key' => 'mfa_required_for', 'value' => 'none']]], $this->bearer($user))
            ->assertStatus(403);
    }

    public function test_admins_policy_only_applies_to_admins(): void
    {
        $this->setPolicy('admins');
        $admin = $this->makeUser('admin@example.com', ['admin' => true]);
        $user = $this->makeUser();

        $this->login($user)->assertOk();
        $this->setupToken($admin);
    }

    public function test_guests_are_never_required(): void
    {
        $this->setPolicy('everyone');
        $guest = $this->makeUser('guest@example.com', ['is_guest' => true]);

        $this->assertFalse(app(TwoFactor::class)->isRequiredFor($guest));
    }

    // ----- setting it up after the password ----------------------------------

    public function test_setting_up_an_authenticator_app_finishes_the_sign_in(): void
    {
        $this->setPolicy('everyone');
        $user = $this->makeUser();
        $token = $this->setupToken($user);

        $secret = $this->send('/api/auth/two-factor/setup/totp', ['setup_token' => $token])
            ->assertOk()
            ->json('data.secret');

        $this->send('/api/auth/two-factor/setup/totp/confirm', ['setup_token' => $token, 'code' => '000000'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'TWO_FACTOR_INVALID_CODE')
            ->assertCookieMissing('refresh_token');

        $response = $this->send('/api/auth/two-factor/setup/totp/confirm', [
            'setup_token' => $token,
            'code' => Totp::codeAt($secret, Totp::timestep() - 1),
        ])
            ->assertOk()
            ->assertJsonStructure(['data' => ['access_token']])
            ->assertCookie('refresh_token');
        $this->assertCount(TwoFactor::RECOVERY_CODE_COUNT, $response->json('data.recovery_codes'));

        // The token is used up, and the next sign-in asks for a code.
        $this->send('/api/auth/two-factor/setup/totp', ['setup_token' => $token])
            ->assertStatus(422)->assertJsonPath('code', 'TWO_FACTOR_SETUP_EXPIRED');
        $this->login($user)->assertStatus(403)->assertJsonPath('code', 'TWO_FACTOR_REQUIRED');
    }

    public function test_setup_token_offers_passkey_registration(): void
    {
        $this->setPolicy('everyone');
        $token = $this->setupToken($this->makeUser());

        $options = $this->send('/api/auth/two-factor/setup/passkey/options', ['setup_token' => $token])
            ->assertOk()->json('data.options');

        $this->assertSame('localhost', $options['rp']['id']);

        // Without real authenticator data the passkey is refused, and no
        // session is opened.
        $this->send('/api/auth/two-factor/setup/passkey', ['setup_token' => $token, 'credential' => ['id' => 'x']])
            ->assertStatus(422)
            ->assertJsonPath('code', 'PASSKEY_REGISTRATION_FAILED')
            ->assertCookieMissing('refresh_token');
    }

    public function test_a_setup_token_is_not_a_session(): void
    {
        $this->setPolicy('everyone');
        $token = $this->setupToken($this->makeUser());

        $this->forgetAuth();
        $this->getJson('/api/users/me', ['Authorization' => 'Bearer ' . $token])->assertStatus(401);

        // Nor does it answer a sign-in challenge.
        $this->send('/api/auth/two-factor', ['two_factor_token' => $token, 'method' => 'totp', 'code' => '123456'])
            ->assertStatus(422)->assertJsonPath('code', 'TWO_FACTOR_EXPIRED');
        $this->send('/api/auth/two-factor/setup/totp', ['setup_token' => 'made-up'])
            ->assertStatus(422)->assertJsonPath('code', 'TWO_FACTOR_SETUP_EXPIRED');
    }

    public function test_a_second_setup_token_stops_working_once_a_factor_exists(): void
    {
        $this->setPolicy('everyone');
        $user = $this->makeUser();
        $first = $this->setupToken($user);
        $second = $this->setupToken($user);

        $secret = $this->send('/api/auth/two-factor/setup/totp', ['setup_token' => $first])->json('data.secret');
        $this->send('/api/auth/two-factor/setup/totp/confirm', [
            'setup_token' => $first,
            'code' => Totp::codeAt($secret, Totp::timestep() - 1),
        ])->assertOk();

        $this->send('/api/auth/two-factor/setup/totp', ['setup_token' => $second])
            ->assertStatus(422)->assertJsonPath('code', 'TWO_FACTOR_SETUP_EXPIRED');
        $this->send('/api/auth/two-factor/setup/passkey/options', ['setup_token' => $second])
            ->assertStatus(422)->assertJsonPath('code', 'TWO_FACTOR_SETUP_EXPIRED');
    }

    public function test_a_password_change_ends_a_setup_token(): void
    {
        $this->setPolicy('everyone');
        $user = $this->makeUser();
        $token = $this->setupToken($user);

        $user->forceFill(['token_version' => (int) $user->token_version + 1])->save();

        $this->send('/api/auth/two-factor/setup/totp', ['setup_token' => $token])
            ->assertStatus(422)->assertJsonPath('code', 'TWO_FACTOR_SETUP_EXPIRED');
    }

    public function test_web_password_reset_leads_to_setup(): void
    {
        $this->setPolicy('everyone');
        $user = $this->makeUser();

        $this->forgetAuth();
        $this->postJson('/api/auth/reset-password', [
            'token' => Password::createToken($user->fresh()),
            'email' => $user->email,
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'TWO_FACTOR_SETUP_REQUIRED')
            ->assertJsonStructure(['data' => ['setup_token']])
            ->assertCookieMissing('refresh_token');
    }

    // ----- the app API --------------------------------------------------------

    public function test_app_sign_in_sends_the_user_to_the_web(): void
    {
        $this->setPolicy('everyone');
        $user = $this->makeUser();

        $this->login($user, '/api/app/v1/auth/login')
            ->assertStatus(403)
            ->assertJsonPath('code', 'TWO_FACTOR_SETUP_REQUIRED')
            ->assertJsonMissingPath('data');

        $this->forgetAuth();
        $this->postJson('/api/app/v1/auth/reset-password', [
            'token' => Password::createToken($user->fresh()),
            'email' => $user->email,
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'TWO_FACTOR_SETUP_REQUIRED')
            ->assertJsonMissingPath('data');
    }

    // ----- people who were already signed in ----------------------------------

    public function test_web_session_ends_at_the_next_refresh(): void
    {
        $user = $this->makeUser();
        $cookie = $this->login($user)->assertOk()->getCookie('refresh_token', false)->getValue();

        $this->setPolicy('everyone');

        $this->webRefresh($cookie)
            ->assertStatus(401)
            ->assertJsonPath('code', 'TWO_FACTOR_SETUP_REQUIRED')
            ->assertCookieMissing('refresh_token');
    }

    public function test_web_sso_session_keeps_refreshing(): void
    {
        $this->setPolicy('everyone');
        $user = $this->makeUser();
        $cookie = AuthTokens::issueRefreshToken($user, 60, true);

        $next = $this->webRefresh($cookie)->assertOk()->getCookie('refresh_token', false)->getValue();

        // The new refresh token is still marked as SSO.
        $this->webRefresh($next)->assertOk();
    }

    public function test_app_session_ends_at_the_next_refresh_but_sso_does_not(): void
    {
        $user = $this->makeUser();
        $password = AuthTokens::issueRefreshToken($user, 60);
        $sso = AuthTokens::issueRefreshToken($user, 60, true);

        $this->setPolicy('everyone');

        $this->send('/api/app/v1/auth/refresh', ['refresh_token' => $password])
            ->assertStatus(401)
            ->assertJsonPath('code', 'TWO_FACTOR_SETUP_REQUIRED');

        $next = $this->send('/api/app/v1/auth/refresh', ['refresh_token' => $sso])
            ->assertOk()->json('data.refresh_token');
        $this->assertTrue(AuthTokens::refreshTokenIsFromSso($next));
    }

    public function test_people_with_a_factor_are_not_affected(): void
    {
        $user = $this->makeUser();
        $this->enableTotp($user);
        $cookie = AuthTokens::issueRefreshToken($user->fresh(), 60);

        $this->setPolicy('everyone');

        $this->webRefresh($cookie)->assertOk();
        $this->login($user)->assertStatus(403)->assertJsonPath('code', 'TWO_FACTOR_REQUIRED');
    }

    // ----- removing factors ------------------------------------------------

    public function test_the_last_factor_cannot_be_removed_when_required(): void
    {
        $user = $this->makeUser();
        $this->enableTotp($user);
        $this->setPolicy('everyone');

        $this->getJson('/api/users/me/two-factor', $this->bearer($user))
            ->assertOk()->assertJsonPath('data.required', true);

        $this->deleteJson('/api/users/me/two-factor/totp', ['password' => 'password'], $this->bearer($user))
            ->assertStatus(422)->assertJsonPath('code', 'TWO_FACTOR_REQUIRED_BY_POLICY');
        $this->assertNotNull($user->fresh()->totp_enabled_at);

        // With a passkey as well, either one can go, but not both.
        $passkey = $this->addPasskey($user);
        $this->deleteJson('/api/users/me/two-factor/totp', ['password' => 'password'], $this->bearer($user))
            ->assertOk();
        $this->deleteJson("/api/users/me/two-factor/passkeys/{$passkey->id}", ['password' => 'password'], $this->bearer($user))
            ->assertStatus(422)->assertJsonPath('code', 'TWO_FACTOR_REQUIRED_BY_POLICY');
        $this->assertTrue($user->passkeys()->exists());
    }

    public function test_factors_can_be_removed_when_not_required(): void
    {
        $this->setPolicy('admins');
        $user = $this->makeUser();
        $this->enableTotp($user);

        $this->getJson('/api/users/me/two-factor', $this->bearer($user))
            ->assertOk()->assertJsonPath('data.required', false);
        $this->deleteJson('/api/users/me/two-factor/totp', ['password' => 'password'], $this->bearer($user))
            ->assertOk();
    }

    public function test_users_list_says_who_must_have_it(): void
    {
        $this->setPolicy('admins');
        $admin = $this->makeUser('admin@example.com', ['admin' => true]);
        $user = $this->makeUser();

        $users = collect($this->getJson('/api/users', $this->bearer($admin))->assertOk()->json('data.users'))->keyBy('id');

        $this->assertTrue($users[$admin->id]['two_factor_required']);
        $this->assertFalse($users[$user->id]['two_factor_required']);
    }

    public function test_admin_reset_still_works_and_setup_is_asked_for_again(): void
    {
        $this->setPolicy('everyone');
        $admin = $this->makeUser('admin@example.com', ['admin' => true]);
        $this->enableTotp($admin);
        $user = $this->makeUser();
        $this->enableTotp($user);

        $this->deleteJson("/api/users/{$user->id}/two-factor", [], $this->bearer($admin))->assertOk();

        $this->assertNull($user->fresh()->totp_enabled_at);
        $this->setupToken($user);
    }
}
