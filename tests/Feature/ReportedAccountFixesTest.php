<?php

namespace Tests\Feature;

use App\Haikunator;
use App\Http\Controllers\SharesController;
use App\Models\ReverseShareInvite;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Reported problems fixed in 0.4.0: changing the email without the current
 * password, registration taking over someone else's invites, two admins from
 * one setup, and share links that were too easy to guess.
 */
class ReportedAccountFixesTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'password-123';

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
            'password' => self::PASSWORD,
        ], ['active' => true, 'admin' => false]);
    }

    private function bearer(User $user): array
    {
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();
        $this->app['tymon.jwt.auth']->unsetToken();

        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user->fresh())];
    }

    // ---- Email changes need the current password

    public function test_web_email_change_needs_the_current_password(): void
    {
        $user = $this->makeUser('me@example.com');

        $this->putJson('/api/users/me', ['email' => 'thief@example.com'], $this->bearer($user))->assertStatus(400);
        $this->putJson('/api/users/me', ['email' => 'thief@example.com', 'current_password' => 'wrong-one'], $this->bearer($user))->assertStatus(400);
        $this->assertSame('me@example.com', $user->fresh()->email);

        $this->putJson('/api/users/me', ['email' => 'new@example.com', 'current_password' => self::PASSWORD], $this->bearer($user))->assertOk();
        $this->assertSame('new@example.com', $user->fresh()->email);
    }

    public function test_web_name_change_still_needs_no_password(): void
    {
        $user = $this->makeUser('me@example.com');

        $this->putJson('/api/users/me', ['name' => 'New Name', 'email' => 'ME@example.com'], $this->bearer($user))->assertOk();
        $this->assertSame('New Name', $user->fresh()->name);
    }

    public function test_app_email_change_needs_the_current_password(): void
    {
        $user = $this->makeUser('me@example.com');

        $this->putJson('/api/app/v1/users/me', ['email' => 'thief@example.com'], $this->bearer($user))
            ->assertStatus(422)
            ->assertJsonPath('code', 'CURRENT_PASSWORD_REQUIRED');
        $this->putJson('/api/app/v1/users/me', ['email' => 'thief@example.com', 'current_password' => 'wrong-one'], $this->bearer($user))
            ->assertStatus(400)
            ->assertJsonPath('code', 'AUTH_INVALID_PASSWORD');
        $this->assertSame('me@example.com', $user->fresh()->email);

        $this->putJson('/api/app/v1/users/me', ['email' => 'new@example.com', 'current_password' => self::PASSWORD], $this->bearer($user))->assertOk();
        $this->assertSame('new@example.com', $user->fresh()->email);
    }

    // ---- Registration doesn't take invites until the email is verified

    private function pendingInviteFor(string $email): ReverseShareInvite
    {
        $inviter = $this->makeUser('inviter@example.com');
        $guest = User::createAccount([
            'name' => 'Guest',
            'email' => 'guest-' . uniqid() . '@guest.local',
            'password' => 'unused-password',
        ], ['active' => true, 'is_guest' => true]);

        return ReverseShareInvite::create([
            'user_id' => $inviter->id,
            'guest_user_id' => $guest->id,
            'recipient_name' => 'Colleague',
            'recipient_email' => $email,
            'message' => 'Send me the files',
            'expires_at' => now()->addDays(7),
        ]);
    }

    private function register(string $prefix, string $email): void
    {
        Setting::where('key', 'self_registration_enabled')->update(['value' => 'true']);
        Setting::where('key', 'self_registration_allow_any_domain')->update(['value' => 'true']);

        $this->postJson("$prefix/register", [
            'name' => 'Squatter',
            'email' => $email,
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ])->assertOk();
    }

    /** @return array<string, array{string}> */
    public static function registrationApis(): array
    {
        return ['web' => ['/api/auth'], 'app' => ['/api/app/v1/auth']];
    }

    #[DataProvider('registrationApis')]
    public function test_registering_does_not_take_pending_invites(string $prefix): void
    {
        $invite = $this->pendingInviteFor('colleague@example.com');
        $guestId = $invite->guest_user_id;

        $this->register($prefix, 'colleague@example.com');

        $this->assertSame($guestId, $invite->fresh()->guest_user_id);
        $this->assertNotNull(User::find($guestId), 'the guest account behind the invite link must survive');
    }

    #[DataProvider('registrationApis')]
    public function test_verifying_the_email_takes_the_invites(string $prefix): void
    {
        $invite = $this->pendingInviteFor('colleague@example.com');

        $this->register($prefix, 'colleague@example.com');
        $user = User::where('email', 'colleague@example.com')->first();

        $this->postJson("$prefix/verify-email", ['email' => $user->email, 'code' => $user->email_verification_code])->assertOk();

        $this->assertSame($user->id, $invite->fresh()->guest_user_id);
    }

    // ---- Setup makes one admin

    public function test_setup_is_refused_while_another_setup_holds_the_lock(): void
    {
        User::query()->delete();
        $lock = Cache::lock('erugo-first-user-setup', 30);
        $this->assertTrue($lock->get());

        $this->postJson('/api/setup', [
            'name' => 'Second',
            'email' => 'second@example.com',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ])->assertStatus(404);
        $this->assertSame(0, User::count());

        $lock->release();
        $this->postJson('/api/setup', [
            'name' => 'First',
            'email' => 'first@example.com',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ])->assertOk();
        $this->assertSame(1, User::where('admin', true)->count());
    }

    // ---- Share links

    public function test_default_share_links_have_a_random_ending(): void
    {
        $id = app(SharesController::class)->generateLongId();

        $this->assertMatchesRegularExpression('/^[a-z]+-[a-z]+-[a-z]+-[a-z]+-[a-km-np-z2-9]{5}$/', $id);
        $this->assertNotSame(Haikunator::shareId(), Haikunator::shareId());
    }
}
