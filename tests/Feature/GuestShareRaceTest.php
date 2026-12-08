<?php

namespace Tests\Feature;

use App\Models\File;
use App\Models\ReverseShareInvite;
use App\Models\Setting;
use App\Models\Share;
use App\Models\UploadSession;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * A reverse-share guest who sends create-share-from-uploads more than once at
 * the same time (double click, several tabs) gets one share. The other
 * requests stop before they create anything, instead of leaving a public
 * share with no owner behind (issue #322).
 */
class GuestShareRaceTest extends TestCase
{
    use RefreshDatabase;

    private array $uploadPaths = [];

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
        foreach ($this->uploadPaths as $path) {
            @unlink($path);
        }
        foreach (Share::all() as $share) {
            $dir = storage_path('app/shares/' . $share->path);
            array_map('unlink', glob($dir . '/*') ?: []);
            @rmdir($dir);
            @rmdir(dirname($dir));
        }
        parent::tearDown();
    }

    /** Invite a guest and return the invite; its guest user is guest_user_id. */
    private function invite(): ReverseShareInvite
    {
        $sender = User::createAccount([
            'name' => 'Sender',
            'email' => 'sender@example.com',
            'password' => 'password',
        ], ['active' => true]);

        $this->actingAs($sender, 'api')->postJson('/api/reverse-shares/invite', [
            'recipient_name' => 'Guest',
            'recipient_email' => 'guest@example.com',
        ])->assertSuccessful();

        return ReverseShareInvite::firstOrFail();
    }

    private function bearer(User $user): array
    {
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();
        $this->app['tymon.jwt.auth']->unsetToken();

        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user->fresh())];
    }

    /** A finished tusd upload owned by $user, as the post-finish hook leaves it. */
    private function upload(User $user): string
    {
        $uploadId = Str::random(16);
        $tempPath = 'uploads/' . $uploadId;
        if (!is_dir(storage_path('app/uploads'))) {
            mkdir(storage_path('app/uploads'), 0755, true);
        }
        file_put_contents(storage_path('app/' . $tempPath), 'guest file');
        $this->uploadPaths[] = storage_path('app/' . $tempPath);

        $file = File::create([
            'name' => 'guest.txt',
            'size' => 10,
            'type' => 'text/plain',
            'share_id' => null,
            'temp_path' => $tempPath,
            'full_path' => null,
        ]);

        UploadSession::create([
            'upload_id' => $uploadId,
            'user_id' => $user->id,
            'filename' => 'guest.txt',
            'filesize' => 10,
            'filetype' => 'text/plain',
            'total_chunks' => 1,
            'chunks_received' => 1,
            'status' => 'complete',
            'file_id' => $file->id,
        ]);

        return $uploadId;
    }

    /** Share folders on disk under this user's id. */
    private function shareDirs(User $user): array
    {
        return glob(storage_path('app/shares/' . $user->id . '/*')) ?: [];
    }

    private function createShare(User $guest, string $uploadId)
    {
        return $this->postJson('/api/uploads/create-share-from-uploads', [
            'upload_id' => $uploadId,
            'uploadIds' => [$uploadId],
            'name' => 'From guest',
            'expiry_date' => Carbon::now()->addDays(3)->toIso8601String(),
        ], $this->bearer($guest));
    }

    private function createShareThroughApp(User $guest, string $uploadId)
    {
        return $this->postJson('/api/app/v1/uploads/create-share', [
            'upload_ids' => [$uploadId],
            'name' => 'From guest',
        ], $this->bearer($guest));
    }

    public function test_guest_creates_one_share_and_releases_the_lock(): void
    {
        $invite = $this->invite();
        $guest = User::findOrFail($invite->guest_user_id);

        $this->createShare($guest, $this->upload($guest))->assertOk();

        $share = Share::sole();
        $this->assertSame($invite->id, $share->invite_id);
        $this->assertNotNull($invite->fresh()->completed_at);
        $this->assertNull(User::find($guest->id));
        $this->assertTrue(Cache::lock('reverse-share-invite:' . $invite->id)->get());
    }

    public function test_second_request_while_the_first_holds_the_lock_creates_nothing(): void
    {
        $invite = $this->invite();
        $guest = User::findOrFail($invite->guest_user_id);
        $uploadId = $this->upload($guest);

        // The first request is still building its share.
        $first = Cache::lock('reverse-share-invite:' . $invite->id, 600);
        $this->assertTrue($first->get());
        $dirsBefore = $this->shareDirs($guest);

        $this->createShare($guest, $uploadId)->assertStatus(409);

        $this->assertSame(0, Share::count());
        $this->assertNotNull(UploadSession::where('upload_id', $uploadId)->first());
        $this->assertNotNull(User::find($guest->id));
        $this->assertNull($invite->fresh()->completed_at);
        $this->assertSame($dirsBefore, $this->shareDirs($guest));

        $first->release();
    }

    public function test_request_after_another_finished_the_invite_creates_nothing(): void
    {
        $invite = $this->invite();
        $guest = User::findOrFail($invite->guest_user_id);
        $uploadId = $this->upload($guest);

        // A parallel request got the share made and finished the invite, but
        // this one was already past authentication. This used to 500 after
        // creating a share with no owner and no invite.
        $invite->finishGuestUpload();
        $dirsBefore = $this->shareDirs($guest);

        $this->createShare($guest, $uploadId)->assertStatus(409);

        $this->assertSame(0, Share::count());
        $this->assertSame($dirsBefore, $this->shareDirs($guest));
    }

    public function test_app_guest_creates_one_share_and_releases_the_lock(): void
    {
        $invite = $this->invite();
        $guest = User::findOrFail($invite->guest_user_id);

        $this->createShareThroughApp($guest, $this->upload($guest))->assertOk();

        $this->assertSame($invite->id, Share::sole()->invite_id);
        $this->assertNull(User::find($guest->id));
        $this->assertTrue(Cache::lock('reverse-share-invite:' . $invite->id)->get());
    }

    public function test_app_request_while_the_first_holds_the_lock_creates_nothing(): void
    {
        $invite = $this->invite();
        $guest = User::findOrFail($invite->guest_user_id);
        $uploadId = $this->upload($guest);

        $first = Cache::lock('reverse-share-invite:' . $invite->id, 600);
        $this->assertTrue($first->get());
        $dirsBefore = $this->shareDirs($guest);

        $this->createShareThroughApp($guest, $uploadId)
            ->assertStatus(409)
            ->assertJsonPath('code', 'INVITE_ALREADY_USED');

        $this->assertSame(0, Share::count());
        $this->assertNotNull(UploadSession::where('upload_id', $uploadId)->first());
        $this->assertSame($dirsBefore, $this->shareDirs($guest));

        $first->release();
    }

    public function test_app_request_after_another_finished_the_invite_creates_nothing(): void
    {
        $invite = $this->invite();
        $guest = User::findOrFail($invite->guest_user_id);
        $uploadId = $this->upload($guest);

        $invite->finishGuestUpload();
        $dirsBefore = $this->shareDirs($guest);

        $this->createShareThroughApp($guest, $uploadId)->assertStatus(409);

        $this->assertSame(0, Share::count());
        $this->assertSame($dirsBefore, $this->shareDirs($guest));
    }
}
