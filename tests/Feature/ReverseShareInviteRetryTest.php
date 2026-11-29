<?php

namespace Tests\Feature;

use App\Jobs\sendEmail;
use App\Models\ReverseShareInvite;
use App\Models\Share;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * A reverse-share invite stays usable until an upload creates a share, so a
 * recipient whose upload failed can open the link again. The emailed link
 * lasts as long as the invite.
 */
class ReverseShareInviteRetryTest extends TestCase
{
    use RefreshDatabase;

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
            'name' => 'Test User',
            'email' => $email,
            'password' => 'password',
        ], ['active' => true]);
    }

    /** Send an invite to a new address and return the token from its email. */
    private function inviteGuest(User $sender, string $path = '/api/reverse-shares/invite'): string
    {
        $this->actingAs($sender, 'api')->postJson($path, [
            'recipient_name' => 'Guest',
            'recipient_email' => 'guest@example.com',
        ])->assertSuccessful();

        $token = null;
        Queue::assertPushed(sendEmail::class, function (sendEmail $job) use (&$token) {
            $token = $job->mailableData['token'] ?? null;
            return $token !== null;
        });

        // Forget the sender's login so the accept call uses only the token.
        $this->app['auth']->forgetGuards();

        return $token;
    }

    private function jwtExpiry(string $encryptedToken): int
    {
        $jwt = Crypt::decryptString($encryptedToken);
        $payload = json_decode(base64_decode(strtr(explode('.', $jwt)[1], '-_', '+/')), true);

        return $payload['exp'];
    }

    public function test_emailed_token_lasts_as_long_as_the_invite(): void
    {
        $token = $this->inviteGuest($this->makeUser('sender@example.com'));

        $invite = ReverseShareInvite::first();
        $this->assertEqualsWithDelta($invite->expires_at->timestamp, $this->jwtExpiry($token), 120);
    }

    public function test_app_api_emailed_token_lasts_as_long_as_the_invite(): void
    {
        $token = $this->inviteGuest($this->makeUser('sender@example.com'), '/api/app/v1/reverse-shares/invite');

        $invite = ReverseShareInvite::first();
        $this->assertEqualsWithDelta($invite->expires_at->timestamp, $this->jwtExpiry($token), 120);
    }

    public function test_issuing_an_invite_token_leaves_the_normal_token_lifetime_alone(): void
    {
        $this->inviteGuest($this->makeUser('sender@example.com'));

        $this->assertSame((int) config('jwt.ttl'), auth('api')->factory()->getTTL());
    }

    public function test_guest_can_open_the_invite_link_more_than_once(): void
    {
        $token = $this->inviteGuest($this->makeUser('sender@example.com'));

        $this->postJson('/api/reverse-shares/accept', ['token' => $token])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/reverse-shares/accept', ['token' => $token])->assertOk();

        $this->assertNull(ReverseShareInvite::first()->used_at);
    }

    public function test_guest_invite_is_refused_once_a_share_was_uploaded(): void
    {
        $token = $this->inviteGuest($this->makeUser('sender@example.com'));
        $invite = ReverseShareInvite::first();

        // An older guest invite: share made, but completed_at never set.
        $share = Share::create([
            'user_id' => null,
            'name' => 'Upload',
            'description' => '',
            'path' => 'test/' . uniqid(),
            'long_id' => 'share-' . uniqid(),
            'size' => 0,
            'file_count' => 0,
            'download_count' => 0,
            'require_email' => false,
            'expires_at' => Carbon::now()->addDays(7),
            'status' => 'ready',
        ]);
        $share->invite_id = $invite->id;
        $share->save();

        $this->postJson('/api/reverse-shares/accept', ['token' => $token])
            ->assertStatus(404)
            ->assertJsonPath('message', 'Invite already used');
    }

    public function test_finishing_a_guest_upload_closes_the_invite(): void
    {
        $this->inviteGuest($this->makeUser('sender@example.com'));
        $invite = ReverseShareInvite::first();

        $invite->finishGuestUpload();

        $invite->refresh();
        $this->assertNotNull($invite->used_at);
        $this->assertNotNull($invite->completed_at);
        $this->assertNull($invite->guest_user_id);
        $this->assertTrue($invite->isFinished());
    }

    public function test_existing_user_can_accept_again_until_they_upload(): void
    {
        $sender = $this->makeUser('sender@example.com');
        $recipient = $this->makeUser('recipient@example.com');

        $this->actingAs($sender, 'api')->postJson('/api/reverse-shares/invite', [
            'recipient_name' => 'Recipient',
            'recipient_email' => 'recipient@example.com',
        ])->assertOk();
        $invite = ReverseShareInvite::first();

        $this->actingAs($recipient, 'api')
            ->postJson('/api/reverse-shares/accept-by-id', ['invite_id' => $invite->id])
            ->assertOk();
        $this->actingAs($recipient, 'api')
            ->postJson('/api/reverse-shares/accept-by-id', ['invite_id' => $invite->id])
            ->assertOk();

        $invite->refresh();
        $this->assertSame($recipient->id, $invite->guest_user_id);

        $invite->markAsCompleted();

        $this->actingAs($recipient, 'api')
            ->postJson('/api/reverse-shares/accept-by-id', ['invite_id' => $invite->id])
            ->assertStatus(400)
            ->assertJsonPath('message', 'Invite already used');
    }
}
