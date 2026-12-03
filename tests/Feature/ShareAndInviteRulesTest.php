<?php

namespace Tests\Feature;

use App\Models\File;
use App\Models\Setting;
use App\Models\Share;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * Guests and restricted accounts can't send invites or make shares, an
 * admin's takedown can't be undone by the owner, and a download limit holds
 * even when the request that checked it was looking at an old count.
 */
class ShareAndInviteRulesTest extends TestCase
{
    use RefreshDatabase;

    private array $dirs = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
        Queue::fake();
        Setting::where('key', 'allow_reverse_shares')->update(['value' => 'true']);
    }

    protected function tearDown(): void
    {
        foreach ($this->dirs as $dir) {
            array_map('unlink', glob($dir . '/*'));
            @rmdir($dir);
        }
        parent::tearDown();
    }

    private function user(array $flags = []): User
    {
        return User::createAccount([
            'name' => 'Someone',
            'email' => 'u' . uniqid() . '@example.com',
            'password' => 'password',
        ], $flags + ['active' => true, 'admin' => false]);
    }

    private function bearer(User $user): array
    {
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();
        $this->app['tymon.jwt.auth']->unsetToken();

        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user->fresh())];
    }

    private function share(User $owner, array $attributes = []): Share
    {
        $path = 'test/' . $owner->id . '/' . uniqid();
        $dir = storage_path('app/shares/' . $path);
        mkdir($dir, 0750, true);
        file_put_contents($dir . '/report.txt', 'the contents');
        $this->dirs[] = $dir;

        $share = Share::create($attributes + [
            'user_id' => $owner->id,
            'name' => 'Report',
            'path' => $path,
            'long_id' => 'share-' . uniqid(),
            'size' => 12,
            'file_count' => 1,
            'download_count' => 0,
            'require_email' => false,
            'expires_at' => Carbon::now()->addDays(7),
            'status' => 'ready',
            'public' => true,
        ]);

        File::create([
            'name' => 'report.txt',
            'original_name' => 'report.txt',
            'size' => 12,
            'type' => 'text/plain',
            'share_id' => $share->id,
            'full_path' => '',
        ]);

        return $share;
    }

    private function invitePayload(): array
    {
        return ['recipient_name' => 'Friend', 'recipient_email' => 'friend@example.com', 'message' => 'Send me the files'];
    }

    public function test_a_guest_cannot_send_invites(): void
    {
        $guest = $this->user(['is_guest' => true]);

        $this->postJson('/api/reverse-shares/invite', $this->invitePayload(), $this->bearer($guest))->assertForbidden();
        $this->postJson('/api/app/v1/reverse-shares/invite', $this->invitePayload(), $this->bearer($guest))->assertForbidden();
    }

    public function test_a_restricted_user_cannot_send_invites(): void
    {
        $restricted = $this->user(['is_restricted' => true]);

        $this->postJson('/api/reverse-shares/invite', $this->invitePayload(), $this->bearer($restricted))->assertForbidden();
        $this->postJson('/api/app/v1/reverse-shares/invite', $this->invitePayload(), $this->bearer($restricted))->assertForbidden();
    }

    public function test_a_normal_user_can_still_send_invites(): void
    {
        $this->postJson('/api/reverse-shares/invite', $this->invitePayload(), $this->bearer($this->user()))->assertOk();
    }

    public function test_a_restricted_user_cannot_create_a_share_through_the_app(): void
    {
        $restricted = $this->user(['is_restricted' => true]);

        $this->postJson('/api/app/v1/uploads/create-share', ['upload_ids' => ['abc']], $this->bearer($restricted))
            ->assertForbidden()
            ->assertJsonPath('code', 'USER_RESTRICTED');
    }

    public function test_owner_cannot_undo_an_admin_takedown(): void
    {
        $owner = $this->user();
        $admin = $this->user(['admin' => true]);
        $share = $this->share($owner);

        $this->postJson("/api/shares/{$share->id}/request-deletion", [], $this->bearer($admin))->assertOk();
        $this->postJson("/api/shares/{$share->id}/undo-deletion", [], $this->bearer($owner))->assertForbidden();

        $this->assertSame('pending_deletion', $share->fresh()->status);

        $this->postJson("/api/shares/{$share->id}/undo-deletion", [], $this->bearer($admin))->assertOk();
        $this->assertSame('ready', $share->fresh()->status);
    }

    public function test_owner_can_undo_their_own_deletion(): void
    {
        $owner = $this->user();
        $share = $this->share($owner);

        $this->postJson("/api/shares/{$share->id}/request-deletion", [], $this->bearer($owner))->assertOk();
        $this->postJson("/api/shares/{$share->id}/undo-deletion", [], $this->bearer($owner))->assertOk();

        $this->assertSame('ready', $share->fresh()->status);
    }

    public function test_download_limit_holds_against_a_stale_count(): void
    {
        $share = $this->share($this->user(), ['download_limit' => 1]);
        $url = "/api/app/v1/shares/{$share->long_id}/download";

        $this->postJson($url)->assertOk();

        // Another request that read the share before that download finished
        // still sees a count of 0 and passes the early check. The count is
        // claimed in the database, so it's refused anyway.
        Share::retrieved(function (Share $s) {
            $s->setRawAttributes(['download_count' => 0] + $s->getAttributes(), true);
        });

        $this->postJson($url)->assertStatus(410)->assertJsonPath('code', 'SHARE_DOWNLOAD_LIMIT_REACHED');
        // Read the table directly: loading a Share would hit the stale-count hook above.
        $this->assertSame(1, (int) \Illuminate\Support\Facades\DB::table('shares')->where('id', $share->id)->value('download_count'));
    }

    public function test_downloads_without_a_limit_keep_counting(): void
    {
        $share = $this->share($this->user());
        $url = "/api/app/v1/shares/{$share->long_id}/download";

        $this->postJson($url)->assertOk();
        $this->postJson($url)->assertOk();

        $this->assertSame(2, (int) Share::whereKey($share->id)->value('download_count'));
    }
}
