<?php

namespace Tests\Feature;

use App\Models\ReverseShareInvite;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * Anyone can type a new email into their profile. Until they prove they own
 * it, it mustn't be trusted for reverse-share invites (or SSO matching, see
 * SsoEmailTrustTest).
 */
class EmailChangeTrustTest extends TestCase
{
    use RefreshDatabase;

    private const COLLEAGUE = 'colleague@example.com';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
        Queue::fake();
    }

    private function makeUser(string $email): User
    {
        return User::createAccount([
            'name' => 'Someone',
            'email' => $email,
            'password' => 'password',
        ], ['active' => true, 'admin' => false]);
    }

    private function bearer(User $user): array
    {
        // Clear the user and token the guard remembers from the last request.
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();
        $this->app['tymon.jwt.auth']->unsetToken();

        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user->fresh())];
    }

    private function inviteFor(string $email): ReverseShareInvite
    {
        $inviter = $this->makeUser('inviter' . uniqid() . '@example.com');

        return ReverseShareInvite::create([
            'user_id' => $inviter->id,
            'recipient_name' => 'Colleague',
            'recipient_email' => $email,
            'message' => 'Send me the files',
            'expires_at' => now()->addDays(7),
        ]);
    }

    public function test_changing_your_own_email_marks_it_unconfirmed(): void
    {
        $user = $this->makeUser('me@example.com');

        $this->putJson('/api/users/me', ['email' => self::COLLEAGUE, 'current_password' => 'password'], $this->bearer($user))->assertOk();

        $this->assertTrue($user->fresh()->email_unconfirmed);
    }

    public function test_changing_your_email_in_the_app_marks_it_unconfirmed(): void
    {
        $user = $this->makeUser('me@example.com');

        $this->putJson('/api/app/v1/users/me', ['email' => self::COLLEAGUE, 'current_password' => 'password'], $this->bearer($user))->assertOk();

        $this->assertTrue($user->fresh()->email_unconfirmed);
    }

    public function test_changing_only_your_name_leaves_the_email_trusted(): void
    {
        $user = $this->makeUser('me@example.com');

        $this->putJson('/api/users/me', ['name' => 'New Name', 'email' => 'me@example.com'], $this->bearer($user))->assertOk();

        $this->assertFalse($user->fresh()->email_unconfirmed);
    }

    public function test_someone_elses_invite_cannot_be_taken_with_a_changed_email(): void
    {
        $attacker = $this->makeUser('attacker@example.com');
        $invite = $this->inviteFor(self::COLLEAGUE);

        $this->putJson('/api/users/me', ['email' => self::COLLEAGUE, 'current_password' => 'password'], $this->bearer($attacker))->assertOk();

        $this->postJson('/api/reverse-shares/accept-by-id', ['invite_id' => $invite->id], $this->bearer($attacker))
            ->assertForbidden();
        $this->postJson('/api/app/v1/reverse-shares/accept-by-id', ['invite_id' => $invite->id], $this->bearer($attacker))
            ->assertStatus(403);

        $this->assertNull($invite->fresh()->guest_user_id);
    }

    public function test_a_password_reset_link_proves_the_new_email(): void
    {
        $user = $this->makeUser('me@example.com');
        $this->putJson('/api/users/me', ['email' => self::COLLEAGUE, 'current_password' => 'password'], $this->bearer($user))->assertOk();

        $token = Password::broker()->createToken($user->fresh());
        $this->postJson('/api/auth/reset-password', [
            'email' => self::COLLEAGUE,
            'token' => $token,
            'password' => 'new-password-1',
            'password_confirmation' => 'new-password-1',
        ])->assertOk();

        $this->assertFalse($user->fresh()->email_unconfirmed);

        $invite = $this->inviteFor(self::COLLEAGUE);
        $this->postJson('/api/reverse-shares/accept-by-id', ['invite_id' => $invite->id], $this->bearer($user))
            ->assertOk();
    }

    public function test_an_account_with_its_original_email_can_accept_its_invite(): void
    {
        $user = $this->makeUser(self::COLLEAGUE);
        $invite = $this->inviteFor(self::COLLEAGUE);

        $this->postJson('/api/reverse-shares/accept-by-id', ['invite_id' => $invite->id], $this->bearer($user))
            ->assertOk();
    }
}
