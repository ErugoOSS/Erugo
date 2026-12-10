<?php

namespace Tests\Feature;

use App\Jobs\sendEmail;
use App\Models\File;
use App\Models\ReverseShareInvite;
use App\Models\Share;
use App\Models\User;
use App\Services\InviteTransfer;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The sender's list of reverse-share invites (issue #113), and withdrawing
 * one that hasn't been used yet.
 */
class ReverseShareListTest extends TestCase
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

    /** Send an invite and return the token from its email (null for an existing user). */
    private function invite(User $sender, string $email): ?string
    {
        $this->actingAs($sender, 'api')->postJson('/api/reverse-shares/invite', [
            'recipient_name' => 'Guest',
            'recipient_email' => $email,
            'message' => 'Please send the photos',
        ])->assertSuccessful();

        $token = null;
        Queue::assertPushed(sendEmail::class, function (sendEmail $job) use (&$token, $email) {
            if ($job->to === $email) {
                $token = $job->mailableData['token'] ?? null;
            }
            return true;
        });
        $this->app['auth']->forgetGuards();

        return $token;
    }

    private function shareFor(ReverseShareInvite $invite): Share
    {
        $share = Share::create([
            'user_id' => $invite->user_id,
            'name' => 'Photos',
            'description' => '',
            'path' => 'test/' . uniqid(),
            'long_id' => 'share-' . uniqid(),
            'size' => 1234,
            'file_count' => 3,
            'download_count' => 0,
            'require_email' => false,
            'expires_at' => Carbon::now()->addDays(7),
            'status' => 'ready',
        ]);
        $share->invite_id = $invite->id;
        $share->save();
        foreach (['a.jpg', 'b.jpg'] as $name) {
            File::create(['name' => $name, 'original_name' => $name, 'size' => 617, 'type' => 'image/jpeg', 'share_id' => $share->id]);
        }

        return $share;
    }

    public function test_the_list_shows_the_senders_invites_with_their_state(): void
    {
        $sender = $this->makeUser('sender@example.com');
        $other = $this->makeUser('other@example.com');
        $this->invite($sender, 'first@example.com');
        $this->invite($sender, 'second@example.com');
        $this->invite($other, 'third@example.com');

        $first = ReverseShareInvite::where('recipient_email', 'first@example.com')->first();
        $share = $this->shareFor($first);
        $first->update(['completed_at' => now()]);

        $response = $this->actingAs($sender, 'api')->getJson('/api/reverse-shares')->assertOk();

        $response->assertJsonPath('data.total', 2);
        $invites = collect($response->json('data.invites'))->keyBy('recipient_email');
        $this->assertSame(['first@example.com', 'second@example.com'], $invites->keys()->sort()->values()->all());
        $this->assertSame('completed', $invites['first@example.com']['status']);
        $this->assertSame($share->long_id, $invites['first@example.com']['share']['long_id']);
        $this->assertSame('Photos', $invites['first@example.com']['share']['name']);
        $this->assertSame(2, $invites['first@example.com']['share']['file_count']);
        $this->assertSame('open', $invites['second@example.com']['status']);
        $this->assertNull($invites['second@example.com']['share']);
        $this->assertSame('Please send the photos', $invites['second@example.com']['message']);
    }

    public function test_opened_and_expired_invites_say_so(): void
    {
        $sender = $this->makeUser('sender@example.com');
        $this->invite($sender, 'opened@example.com');
        $this->invite($sender, 'late@example.com');
        ReverseShareInvite::where('recipient_email', 'opened@example.com')->first()->markAsUsed();
        ReverseShareInvite::where('recipient_email', 'late@example.com')->update(['expires_at' => now()->subDay()]);

        $invites = collect($this->actingAs($sender, 'api')->getJson('/api/reverse-shares')->json('data.invites'))
            ->keyBy('recipient_email');

        $this->assertSame('opened', $invites['opened@example.com']['status']);
        $this->assertSame('expired', $invites['late@example.com']['status']);
    }

    public function test_a_revoked_guest_invite_link_stops_working(): void
    {
        $sender = $this->makeUser('sender@example.com');
        $token = $this->invite($sender, 'guest@example.com');
        $invite = ReverseShareInvite::first();
        $guestId = $invite->guest_user_id;
        $this->assertNotNull($guestId);

        $this->actingAs($sender, 'api')->deleteJson('/api/reverse-shares/' . $invite->id)
            ->assertOk()
            ->assertJsonPath('data.invite.status', 'revoked');
        $this->app['auth']->forgetGuards();

        $this->assertNull(User::find($guestId));
        // The guest account behind the token is gone, so the token no longer signs anyone in.
        $this->postJson('/api/reverse-shares/accept', ['token' => $token])->assertUnauthorized();
        $this->postJson('/api/app/v1/reverse-shares/accept', ['token' => $token])->assertClientError();
    }

    public function test_revoking_an_existing_users_invite_keeps_the_user(): void
    {
        $sender = $this->makeUser('sender@example.com');
        $recipient = $this->makeUser('member@example.com');
        $this->invite($sender, 'member@example.com');
        $invite = ReverseShareInvite::first();

        // The recipient accepted it by signing in.
        $this->actingAs($recipient, 'api')->postJson('/api/reverse-shares/accept-by-id', ['invite_id' => $invite->id])
            ->assertOk();
        $this->app['auth']->forgetGuards();

        $this->actingAs($sender, 'api')->deleteJson('/api/reverse-shares/' . $invite->id)->assertOk();
        $this->app['auth']->forgetGuards();

        $this->assertNotNull(User::find($recipient->id));
        $this->assertNull($invite->fresh()->guest_user_id);
        $this->assertTrue($invite->fresh()->expires_at->isFuture());
        $this->actingAs($recipient, 'api')->postJson('/api/reverse-shares/accept-by-id', ['invite_id' => $invite->id])
            ->assertStatus(400)
            ->assertJsonPath('message', 'Invite expired');
        $this->postJson('/api/app/v1/reverse-shares/accept-by-id', ['invite_id' => $invite->id])
            ->assertStatus(410)
            ->assertJsonPath('code', 'INVITE_EXPIRED');
    }

    public function test_a_revoked_invite_does_not_move_to_a_later_account_for_the_address(): void
    {
        $sender = $this->makeUser('sender@example.com');
        $this->invite($sender, 'guest@example.com');
        $invite = ReverseShareInvite::first();
        $invite->markAsUsed();

        $this->actingAs($sender, 'api')->deleteJson('/api/reverse-shares/' . $invite->id)->assertOk();

        // The recipient makes a real account for the address later.
        InviteTransfer::toUser($this->makeUser('guest@example.com'));

        $this->assertNull($invite->fresh()->guest_user_id);
    }

    public function test_an_invite_with_files_cannot_be_revoked(): void
    {
        $sender = $this->makeUser('sender@example.com');
        $this->invite($sender, 'guest@example.com');
        $invite = ReverseShareInvite::first();
        $this->shareFor($invite);

        $this->actingAs($sender, 'api')->deleteJson('/api/reverse-shares/' . $invite->id)->assertStatus(409);
        $this->assertNull($invite->fresh()->revoked_at);
    }

    public function test_an_invite_cannot_be_revoked_while_its_upload_becomes_a_share(): void
    {
        $sender = $this->makeUser('sender@example.com');
        $this->invite($sender, 'guest@example.com');
        $invite = ReverseShareInvite::first();

        // The guest's upload is being turned into a share (buildGuestShare holds this).
        $lock = Cache::lock('reverse-share-invite:' . $invite->id, 600);
        $this->assertTrue($lock->get());

        try {
            $this->actingAs($sender, 'api')->deleteJson('/api/reverse-shares/' . $invite->id)->assertStatus(409);
        } finally {
            $lock->release();
        }

        $invite->refresh();
        $this->assertNull($invite->revoked_at);
        $this->assertNotNull(User::find($invite->guest_user_id));
    }

    public function test_only_the_sender_sees_or_revokes_an_invite(): void
    {
        $sender = $this->makeUser('sender@example.com');
        $other = $this->makeUser('other@example.com');
        $this->invite($sender, 'guest@example.com');
        $invite = ReverseShareInvite::first();

        $this->actingAs($other, 'api')->deleteJson('/api/reverse-shares/' . $invite->id)->assertStatus(404);
        $this->actingAs($other, 'api')->getJson('/api/reverse-shares')->assertJsonPath('data.total', 0);
        $this->assertNull($invite->fresh()->revoked_at);
    }

    public function test_guests_cannot_list_invites(): void
    {
        $sender = $this->makeUser('sender@example.com');
        $this->invite($sender, 'guest@example.com');
        $guest = User::find(ReverseShareInvite::first()->guest_user_id);

        $this->actingAs($guest, 'api')->getJson('/api/reverse-shares')->assertStatus(401);
    }
}
