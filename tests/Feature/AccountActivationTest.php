<?php

namespace Tests\Feature;

use App\Jobs\sendEmail;
use App\Mail\emailVerificationMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * Self-registered accounts are inactive until their email is verified.
 * Older versions let them log in anyway, so after upgrading some people were
 * locked out. Admins can now see and activate those accounts or send a new
 * code, and the login tells the person to verify.
 */
class AccountActivationTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'password-123';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
        Queue::fake();

        $this->admin = User::createAccount([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'password',
        ], ['active' => true, 'admin' => true]);
    }

    /**
     * An account as self-registration left it before older versions started
     * checking: inactive, email never verified.
     */
    private function unverified(): User
    {
        return User::createAccount([
            'name' => 'Locked Out',
            'email' => 'locked@example.com',
            'password' => self::PASSWORD,
        ], ['active' => false]);
    }

    private function asAdmin(): array
    {
        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($this->admin)];
    }

    public function test_admin_user_list_shows_who_is_not_active(): void
    {
        $user = $this->unverified();

        $users = collect($this->getJson('/api/users', $this->asAdmin())->assertOk()->json('data.users'));

        $this->assertFalse((bool) $users->firstWhere('id', $user->id)['active']);
        $this->assertTrue((bool) $users->firstWhere('id', $this->admin->id)['active']);
    }

    public function test_admin_can_activate_an_account_and_the_user_can_then_log_in(): void
    {
        $user = $this->unverified();

        $response = $this->postJson("/api/users/{$user->id}/activate", [], $this->asAdmin())->assertOk();
        // The web API sends active as 1 or 0.
        $this->assertTrue((bool) $response->json('data.user.active'));

        $fresh = $user->fresh();
        $this->assertTrue((bool) $fresh->active);
        $this->assertNotNull($fresh->email_verified_at);

        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => self::PASSWORD])->assertOk();
    }

    public function test_admin_can_activate_through_the_app_api(): void
    {
        $user = $this->unverified();

        $this->postJson("/api/app/v1/users/{$user->id}/activate", [], $this->asAdmin())
            ->assertOk()
            ->assertJsonPath('data.user.active', true);
    }

    public function test_admin_can_resend_the_activation_code(): void
    {
        $user = $this->unverified();

        $this->postJson("/api/users/{$user->id}/resend-activation", [], $this->asAdmin())->assertOk();

        $code = $user->fresh()->email_verification_code;
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        Queue::assertPushed(sendEmail::class);

        // The code from the email activates the account.
        $this->postJson('/api/auth/verify-email', ['email' => $user->email, 'code' => $code])->assertOk();
        $this->assertTrue((bool) $user->fresh()->active);
    }

    public function test_resend_is_refused_for_an_active_account(): void
    {
        $this->postJson("/api/users/{$this->admin->id}/resend-activation", [], $this->asAdmin())->assertStatus(400);
        $this->postJson("/api/app/v1/users/{$this->admin->id}/resend-activation", [], $this->asAdmin())
            ->assertStatus(400)
            ->assertJsonPath('code', 'USER_ALREADY_ACTIVE');
    }

    public function test_only_admins_can_activate_or_resend(): void
    {
        $user = $this->unverified();
        $other = User::createAccount([
            'name' => 'Plain',
            'email' => 'plain@example.com',
            'password' => 'password',
        ], ['active' => true, 'admin' => false]);
        $headers = ['Authorization' => 'Bearer ' . JWTAuth::fromUser($other)];

        $this->postJson("/api/users/{$user->id}/activate", [], $headers)->assertForbidden();
        $this->postJson("/api/users/{$user->id}/resend-activation", [], $headers)->assertForbidden();
        $this->postJson("/api/app/v1/users/{$user->id}/activate", [], $headers)->assertForbidden();

        $this->assertFalse((bool) $user->fresh()->active);
    }

    public function test_login_tells_an_unverified_user_to_verify(): void
    {
        $user = $this->unverified();

        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => self::PASSWORD])
            ->assertForbidden()
            ->assertJsonPath('code', 'EMAIL_NOT_VERIFIED');

        $this->postJson('/api/app/v1/auth/login', ['email' => $user->email, 'password' => self::PASSWORD])
            ->assertForbidden()
            ->assertJsonPath('code', 'AUTH_ACCOUNT_INACTIVE')
            ->assertJsonPath('data.email_verification_required', true);
    }

    public function test_login_with_a_wrong_password_says_nothing_about_verification(): void
    {
        $user = $this->unverified();

        $response = $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'wrong-password'])
            ->assertUnauthorized();

        $this->assertNull($response->json('code'));
    }

    public function test_an_inactive_account_with_a_verified_email_is_not_sent_to_verify(): void
    {
        $user = $this->unverified();
        $user->forceFill(['email_verified_at' => now()])->save();

        $response = $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => self::PASSWORD])
            ->assertForbidden();

        $this->assertNull($response->json('code'));
    }
}
