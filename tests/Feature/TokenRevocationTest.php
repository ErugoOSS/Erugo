<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * A password change has to sign out every other session, and an access token
 * must not be swappable for a long-lived refresh token.
 */
class TokenRevocationTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'old-password-1';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
        Queue::fake();
    }

    private function makeUser(array $flags = []): User
    {
        return User::createAccount([
            'name' => 'Token User',
            'email' => 'user' . uniqid() . '@example.com',
            'password' => self::PASSWORD,
        ], $flags + ['active' => true, 'admin' => false]);
    }

    /**
     * In production each request starts clean. In a test the guard and
     * jwt-auth remember the last user and token, so clear them, or a request
     * would be judged by the previous request's token.
     */
    private function fresh(): static
    {
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();
        $this->app['tymon.jwt.auth']->unsetToken();

        return $this;
    }

    private function webLogin(User $user): array
    {
        $response = $this->fresh()->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => self::PASSWORD,
        ])->assertOk();

        return [
            'access' => $response->json('data.access_token'),
            'refresh' => $response->getCookie('refresh_token', false)->getValue(),
        ];
    }

    private function appLogin(User $user): array
    {
        $response = $this->fresh()->postJson('/api/app/v1/auth/login', [
            'email' => $user->email,
            'password' => self::PASSWORD,
        ])->assertOk();

        return [
            'access' => $response->json('data.access_token'),
            'refresh' => $response->json('data.refresh_token'),
        ];
    }

    private function me(string $accessToken)
    {
        return $this->fresh()->getJson('/api/users/me', ['Authorization' => 'Bearer ' . $accessToken]);
    }

    private function webRefresh(string $cookieValue)
    {
        // JSON test requests only carry cookies with credentials on.
        return $this->fresh()
            ->withCredentials()
            ->withUnencryptedCookie('refresh_token', $cookieValue)
            ->postJson('/api/auth/refresh');
    }

    private function appRefresh(string $token)
    {
        return $this->fresh()->postJson('/api/app/v1/auth/refresh', ['refresh_token' => $token]);
    }

    public function test_tokens_work_before_any_change(): void
    {
        $user = $this->makeUser();
        $web = $this->webLogin($user);
        $app = $this->appLogin($user);

        $this->me($web['access'])->assertOk();
        $this->me($app['access'])->assertOk();
        $this->webRefresh($web['refresh'])->assertOk();
        $this->appRefresh($app['refresh'])->assertOk();
    }

    public function test_web_password_change_signs_out_other_sessions_but_keeps_this_one(): void
    {
        $user = $this->makeUser();
        $other = $this->appLogin($user);
        $mine = $this->webLogin($user);

        $response = $this->fresh()->putJson('/api/users/me', [
            'password' => 'new-password-1',
            'password_confirmation' => 'new-password-1',
            'current_password' => self::PASSWORD,
        ], ['Authorization' => 'Bearer ' . $mine['access']])->assertOk();

        $this->me($other['access'])->assertUnauthorized();
        $this->appRefresh($other['refresh'])->assertUnauthorized();
        $this->me($mine['access'])->assertUnauthorized();
        $this->webRefresh($mine['refresh'])->assertUnauthorized();

        // The browser that changed the password got a new refresh cookie.
        $newCookie = $response->getCookie('refresh_token', false)->getValue();
        $this->webRefresh($newCookie)->assertOk();
    }

    public function test_app_password_change_signs_out_other_sessions_and_returns_new_tokens(): void
    {
        $user = $this->makeUser();
        $other = $this->webLogin($user);
        $mine = $this->appLogin($user);

        $response = $this->fresh()->postJson('/api/app/v1/users/me/change-password', [
            'current_password' => self::PASSWORD,
            'password' => 'new-password-1',
            'password_confirmation' => 'new-password-1',
        ], ['Authorization' => 'Bearer ' . $mine['access']])->assertOk();

        $this->me($other['access'])->assertUnauthorized();
        $this->webRefresh($other['refresh'])->assertUnauthorized();
        $this->appRefresh($mine['refresh'])->assertUnauthorized();

        $this->me($response->json('data.access_token'))->assertOk();
        $this->appRefresh($response->json('data.refresh_token'))->assertOk();
    }

    public function test_admin_forced_reset_signs_the_user_out(): void
    {
        $admin = $this->makeUser(['admin' => true]);
        $user = $this->makeUser();
        $session = $this->appLogin($user);
        $adminSession = $this->webLogin($admin);

        $this->fresh()->postJson("/api/users/{$user->id}/force-reset-password", [], [
            'Authorization' => 'Bearer ' . $adminSession['access'],
        ])->assertOk();

        $this->me($session['access'])->assertUnauthorized();
        $this->appRefresh($session['refresh'])->assertUnauthorized();
    }

    public function test_password_reset_link_signs_out_every_session(): void
    {
        $user = $this->makeUser();
        $session = $this->appLogin($user);

        $token = \Illuminate\Support\Facades\Password::broker()->createToken($user);

        $this->fresh()->postJson('/api/auth/reset-password', [
            'email' => $user->email,
            'token' => $token,
            'password' => 'new-password-1',
            'password_confirmation' => 'new-password-1',
        ])->assertOk();

        $this->me($session['access'])->assertUnauthorized();
        $this->appRefresh($session['refresh'])->assertUnauthorized();
    }

    public function test_app_refresh_refuses_an_access_token(): void
    {
        $session = $this->appLogin($this->makeUser());

        $this->appRefresh($session['access'])->assertUnauthorized();
    }

    public function test_web_refresh_refuses_an_access_token(): void
    {
        $session = $this->webLogin($this->makeUser());

        $this->webRefresh($session['access'])->assertUnauthorized();
    }
}
