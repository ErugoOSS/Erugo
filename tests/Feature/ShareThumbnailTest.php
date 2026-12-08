<?php

namespace Tests\Feature;

use App\Models\File;
use App\Models\Share;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Intervention\Image\Drivers\Imagick\Driver;
use Intervention\Image\ImageManager;
use Tests\TestCase;

/**
 * The share page shows thumbnails, so anyone who can read a share can fetch
 * them, and nobody else can.
 */
class ShareThumbnailTest extends TestCase
{
    use RefreshDatabase;

    /** Folders to remove afterwards. */
    private array $cleanup = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
        Queue::fake();
    }

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $path) {
            if (is_file($path)) {
                unlink($path);
            } elseif (is_dir($path)) {
                array_map('unlink', glob($path . '/*'));
                rmdir($path);
            }
        }
        parent::tearDown();
    }

    private function png(int $width = 1600, int $height = 800): string
    {
        return (string) (new ImageManager(new Driver()))->create($width, $height)->fill('ff0000')->toPng();
    }

    /**
     * A share whose files are [name => contents]. With $zipped the files are
     * only in the share's zip, as they are once a multi-file share is ready.
     */
    private function makeShare(array $files, array $attributes = [], bool $zipped = false): Share
    {
        $owner = User::createAccount([
            'name' => 'Owner',
            'email' => 'owner' . uniqid() . '@example.com',
            'password' => 'password',
        ], ['active' => true]);

        $path = 'test/' . $owner->id . '/' . uniqid();
        $folder = storage_path('app/shares/' . $path);

        if ($zipped) {
            @mkdir(dirname($folder), 0750, true);
            $zip = new \ZipArchive();
            $zip->open($folder . '.zip', \ZipArchive::CREATE);
            foreach ($files as $name => $contents) {
                $zip->addFromString($name, $contents);
            }
            $zip->close();
            $this->cleanup[] = $folder . '.zip';
        } else {
            mkdir($folder, 0750, true);
            foreach ($files as $name => $contents) {
                file_put_contents($folder . '/' . $name, $contents);
            }
            $this->cleanup[] = $folder;
        }

        $share = Share::create(array_merge([
            'user_id' => $owner->id,
            'name' => 'Holiday',
            'path' => $path,
            'long_id' => 'share-' . uniqid(),
            'size' => 1,
            'file_count' => count($files),
            'download_limit' => null,
            'download_count' => 0,
            'require_email' => false,
            'expires_at' => Carbon::now()->addDays(7),
            'status' => 'ready',
        ], $attributes));

        foreach ($files as $name => $contents) {
            File::create([
                'share_id' => $share->id,
                'name' => $name,
                'original_name' => $name,
                'type' => str_ends_with($name, '.png') ? 'image/png' : 'text/plain',
                'size' => strlen($contents),
            ]);
        }

        $this->cleanup[] = storage_path('app/shares/thumbs/' . $share->id);

        return $share->fresh();
    }

    private function thumbUrl(Share $share, string $name = 'photo.png', array $headers = []): ?string
    {
        $files = $this->getJson("/api/shares/{$share->long_id}", $headers)->assertOk()->json('data.share.files');

        return collect($files)->firstWhere('name', $name)['thumbnail_url'];
    }

    private function widthOf($response): int
    {
        return (new ImageManager(new Driver()))->read($response->baseResponse->getFile()->getPathname())->width();
    }

    public function test_share_lists_a_thumbnail_for_files_that_can_have_one(): void
    {
        $share = $this->makeShare(['photo.png' => $this->png(), 'notes.txt' => 'hello']);

        $this->assertNotNull($this->thumbUrl($share, 'photo.png'));
        $this->assertNull($this->thumbUrl($share, 'notes.txt'));
    }

    public function test_thumbnail_is_served_without_counting_a_download(): void
    {
        $share = $this->makeShare(['photo.png' => $this->png()]);

        $response = $this->get($this->thumbUrl($share))->assertOk()->assertHeader('Content-Type', 'image/webp');

        $this->assertSame(200, $this->widthOf($response));
        $this->assertSame(0, $share->fresh()->download_count);
    }

    public function test_thumbnail_comes_out_of_the_zip_once_the_share_is_zipped(): void
    {
        $share = $this->makeShare(['photo.png' => $this->png(), 'notes.txt' => 'hello'], [], zipped: true);

        $response = $this->get($this->thumbUrl($share) . '?size=medium')->assertOk();

        $this->assertSame(600, $this->widthOf($response));
    }

    public function test_file_without_a_thumbnail_is_not_found(): void
    {
        $share = $this->makeShare(['photo.png' => $this->png(), 'notes.txt' => 'hello']);
        $notes = $share->files->firstWhere('name', 'notes.txt');

        $this->get("/api/shares/{$share->long_id}/files/{$notes->id}/thumb")->assertNotFound();
    }

    public function test_file_from_another_share_is_not_found(): void
    {
        $share = $this->makeShare(['photo.png' => $this->png()]);
        $other = $this->makeShare(['photo.png' => $this->png()]);

        $this->get("/api/shares/{$share->long_id}/files/{$other->files[0]->id}/thumb")->assertNotFound();
    }

    public function test_protected_share_needs_the_token_from_unlocking(): void
    {
        $share = $this->makeShare(['photo.png' => $this->png()], ['password' => Hash::make('hunter2')]);
        $bare = "/api/shares/{$share->long_id}/files/{$share->files[0]->id}/thumb";

        $this->get($bare)->assertNotFound();
        $this->get($bare . '?t=' . (time() + 60) . '.nonsense')->assertNotFound();

        $url = $this->thumbUrl($share, 'photo.png', ['X-Share-Password' => 'hunter2']);
        $this->assertStringContainsString('?t=', $url);
        $response = $this->get($url)->assertOk();
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
    }

    public function test_token_stops_working_when_the_password_changes_and_on_other_shares(): void
    {
        $share = $this->makeShare(['photo.png' => $this->png()], ['password' => Hash::make('hunter2')]);
        $other = $this->makeShare(['photo.png' => $this->png()], ['password' => Hash::make('hunter2')]);
        $url = $this->thumbUrl($share, 'photo.png', ['X-Share-Password' => 'hunter2']);
        $token = substr($url, strpos($url, '?t='));

        $this->get("/api/shares/{$other->long_id}/files/{$other->files[0]->id}/thumb" . $token)->assertNotFound();

        $share->update(['password' => Hash::make('something else')]);
        $this->get($url)->assertNotFound();
    }

    public function test_expired_and_used_up_shares_give_no_thumbnails(): void
    {
        $expired = $this->makeShare(['photo.png' => $this->png()], ['expires_at' => Carbon::now()->subDay()]);
        $usedUp = $this->makeShare(['photo.png' => $this->png()], ['download_limit' => 1, 'download_count' => 1]);

        foreach ([$expired, $usedUp] as $share) {
            $this->get("/api/shares/{$share->long_id}/files/{$share->files[0]->id}/thumb")->assertNotFound();
        }
    }

    public function test_share_with_a_download_limit_does_not_get_the_large_size(): void
    {
        $limited = $this->makeShare(['photo.png' => $this->png()], ['download_limit' => 5]);
        $open = $this->makeShare(['photo.png' => $this->png()]);

        $this->assertSame(600, $this->widthOf($this->get($this->thumbUrl($limited) . '?size=large')->assertOk()));
        $this->assertSame(1200, $this->widthOf($this->get($this->thumbUrl($open) . '?size=large')->assertOk()));
    }

    public function test_file_that_cannot_be_converted_is_only_tried_once(): void
    {
        $share = $this->makeShare(['photo.png' => 'not really a png']);
        $url = "/api/shares/{$share->long_id}/files/{$share->files[0]->id}/thumb";

        $this->get($url)->assertNotFound();
        $this->assertFileExists(storage_path("app/shares/thumbs/{$share->id}/{$share->files[0]->id}.failed"));
        $this->get($url)->assertNotFound();
    }

    public function test_jpeg_named_dng_still_gets_a_thumbnail(): void
    {
        $jpeg = (string) (new ImageManager(new Driver()))->create(800, 400)->fill('00ff00')->toJpeg();
        $share = $this->makeShare(['IMG_0001.DNG' => $jpeg]);
        $share->files[0]->update(['type' => 'image/x-adobe-dng']);

        $this->get($this->thumbUrl($share, 'IMG_0001.DNG'))->assertOk();
    }

    public function test_wrong_share_names_are_cut_off_like_lookups(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->get("/api/shares/no-such-share-{$i}/files/1/thumb")->assertNotFound();
        }

        $this->get('/api/shares/no-such-share/files/1/thumb')->assertStatus(429);
    }
}
