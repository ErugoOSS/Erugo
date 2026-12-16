<?php

namespace Tests\Feature;

use App\Models\File;
use App\Models\Liveshare;
use App\Models\LiveshareFile;
use App\Models\Setting;
use App\Models\UploadSession;
use App\Models\User;
use App\Services\AutoTaggingService;
use App\Services\SettingsService;
use App\Services\StorageEncryption;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Intervention\Image\Drivers\Imagick\Driver;
use Intervention\Image\ImageManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;
use ZipArchive;

/**
 * Live shares follow the same rules as shares: content that looks like an
 * Erugo ciphertext is wrapped before it is in the live share (refused
 * without a key), other content is encrypted once it is in place when
 * encryption is on, and everything that reads a file (downloads, zips,
 * thumbnails, auto-tagging) reads its content, encrypted or not.
 */
class EncryptedLiveshareTest extends TestCase
{
    use RefreshDatabase;

    private const WEB = '/api/liveshares';
    private const APP = '/api/app/v1/liveshares';

    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();
        // A storage folder of its own, so the commands only see these files.
        $this->storage = sys_get_temp_dir() . '/erugo-enc-live-' . uniqid();
        mkdir($this->storage . '/logs', 0755, true);
        mkdir($this->storage . '/app/uploads', 0755, true);
        $this->app->useStoragePath($this->storage);
        Cache::flush();
        Mail::fake();
        $this->seed();
        config(['erugo.liveshares' => true]);
        config(['app.storage_encryption_key' => base64_encode(str_repeat('L', 32))]);
        $this->setEnabled(false);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->storage);
        parent::tearDown();
    }

    private function removeTree(string $dir): void
    {
        if (is_link($dir) || is_file($dir)) {
            unlink($dir);
            return;
        }
        if (!is_dir($dir)) {
            return;
        }
        foreach (array_diff(scandir($dir), ['.', '..']) as $item) {
            $this->removeTree($dir . '/' . $item);
        }
        rmdir($dir);
    }

    private function setEnabled(bool $on): void
    {
        Setting::where('key', StorageEncryption::SETTING_ENABLED)->update(['value' => $on ? 'true' : 'false']);
        app(SettingsService::class)->clearCache();
    }

    private function withoutKey(): void
    {
        config(['app.storage_encryption_key' => '']);
        $this->app->forgetInstance(StorageEncryption::class);
    }

    private function bearer(User $user): array
    {
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();
        $this->app['tymon.jwt.auth']->unsetToken();

        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user->fresh())];
    }

    private function liveshare(User $owner, array $attributes = []): Liveshare
    {
        return Liveshare::create($attributes + [
            'user_id' => $owner->id,
            'name' => 'Live',
            'long_id' => Str::random(12),
            'path' => Str::random(12),
        ]);
    }

    /** An Erugo ciphertext of $secret, as someone who copied it off a disk has it. */
    private function ciphertext(string $secret): string
    {
        $path = tempnam(sys_get_temp_dir(), 'erugo-ct');
        file_put_contents($path, $secret);
        app(StorageEncryption::class)->encryptFile($path);
        $bytes = file_get_contents($path);
        unlink($path);

        return $bytes;
    }

    /** A finished tusd upload, as the post-finish hook leaves it. */
    private function upload(User $user, string $name, string $content, string $type = 'application/octet-stream'): string
    {
        $uploadId = bin2hex(random_bytes(8));
        file_put_contents(storage_path('app/uploads/' . $uploadId), $content);
        file_put_contents(storage_path('app/uploads/' . $uploadId . '.info'), '{}');

        $file = File::create([
            'name' => $name,
            'original_name' => $name,
            'size' => strlen($content),
            'type' => $type,
            'temp_path' => 'uploads/' . $uploadId,
            'storage_id' => (string) Str::uuid(),
        ]);
        UploadSession::create([
            'upload_id' => $uploadId,
            'user_id' => $user->id,
            'filename' => $name,
            'filesize' => strlen($content),
            'filetype' => $type,
            'total_chunks' => 1,
            'chunks_received' => 1,
            'status' => 'complete',
            'file_id' => $file->id,
        ]);

        return $uploadId;
    }

    private function addFiles(string $api, Liveshare $liveshare, User $user, array $uploadIds)
    {
        return $this->postJson("{$api}/{$liveshare->long_id}/files", ['uploadIds' => $uploadIds], $this->bearer($user));
    }

    private function stored(Liveshare $liveshare, string $name): string
    {
        return storage_path('app/liveshares/' . $liveshare->id . '/' . LiveshareFile::where('original_name', $name)->value('full_path'));
    }

    private function fileId(string $name): int
    {
        return LiveshareFile::where('original_name', $name)->value('id');
    }

    private function png(int $width, int $height): string
    {
        return (string) (new ImageManager(new Driver()))->create($width, $height)->fill('ff0000')->toPng();
    }

    private function unzip(string $bytes): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'erugo-zip-test');
        file_put_contents($tmp, $bytes);
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($tmp, ZipArchive::CHECKCONS) === true, 'zip should open and be consistent');
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entries[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }
        $zip->close();
        unlink($tmp);
        ksort($entries);

        return $entries;
    }

    private function thumbWorkDirs(): array
    {
        return array_merge(glob(sys_get_temp_dir() . '/erugo_thumb_*') ?: [], glob(sys_get_temp_dir() . '/erugo_tag_*') ?: []);
    }

    public static function apis(): array
    {
        return ['web' => [self::WEB], 'app' => [self::APP]];
    }

    // ── adding files ────────────────────────────────────────────────────────

    #[DataProvider('apis')]
    public function test_added_files_are_encrypted_when_encryption_is_on(string $api): void
    {
        $this->setEnabled(true);
        $user = User::factory()->create();
        $liveshare = $this->liveshare($user);
        $big = random_bytes(StorageEncryption::CHUNK_SIZE + 100);
        $png = $this->png(40, 20);

        $this->addFiles($api, $liveshare, $user, [
            $this->upload($user, 'big.bin', $big),
            $this->upload($user, 'wide.png', $png, 'image/png'),
        ])->assertCreated();

        foreach (['big.bin', 'wide.png'] as $name) {
            $this->assertTrue(StorageEncryption::isEncrypted($this->stored($liveshare, $name)), $name);
        }
        // Tagged from the content, the size counted is the content's.
        $this->assertContains('landscape', LiveshareFile::find($this->fileId('wide.png'))->tags->pluck('name')->all());
        $this->assertSame(strlen($big) + strlen($png), (int) $liveshare->fresh()->size);
        $this->assertSame($big, $this->get("{$api}/{$liveshare->long_id}/files/{$this->fileId('big.bin')}/download", $this->bearer($user))->assertOk()->streamedContent());
    }

    #[DataProvider('apis')]
    public function test_added_files_stay_plain_when_encryption_is_off(string $api): void
    {
        $user = User::factory()->create();
        $liveshare = $this->liveshare($user);

        $this->addFiles($api, $liveshare, $user, [$this->upload($user, 'a.txt', 'aaa')])->assertCreated();

        $this->assertSame('aaa', file_get_contents($this->stored($liveshare, 'a.txt')));
    }

    #[DataProvider('apis')]
    public function test_an_uploaded_ciphertext_is_wrapped_and_sent_back_as_uploaded(string $api): void
    {
        $user = User::factory()->create();
        $liveshare = $this->liveshare($user);
        $ciphertext = $this->ciphertext('secret');

        $this->addFiles($api, $liveshare, $user, [$this->upload($user, 'copy.bin', $ciphertext)])->assertCreated();

        $stored = $this->stored($liveshare, 'copy.bin');
        $this->assertNotSame($ciphertext, file_get_contents($stored), 'wrapped, not stored as it is');
        $response = $this->get("{$api}/{$liveshare->long_id}/files/{$this->fileId('copy.bin')}/download", $this->bearer($user))->assertOk();
        $this->assertSame($ciphertext, $response->streamedContent());
    }

    #[DataProvider('apis')]
    public function test_an_uploaded_ciphertext_without_a_key_is_refused(string $api): void
    {
        $user = User::factory()->create();
        $liveshare = $this->liveshare($user);
        $uploadId = $this->upload($user, 'copy.bin', $this->ciphertext('secret'));
        $plainId = $this->upload($user, 'a.txt', 'aaa');
        $this->withoutKey();

        $response = $this->addFiles($api, $liveshare, $user, [$plainId, $uploadId])->assertStatus(422);

        $this->assertStringContainsString('copy.bin', $response->json('message'));
        if ($api === self::APP) {
            $this->assertSame('FILE_REFUSED', $response->json('code'));
        }
        $this->assertSame(0, LiveshareFile::count());
        $this->assertFileExists(storage_path('app/uploads/' . $uploadId));
        $this->assertFileExists(storage_path('app/uploads/' . $plainId));
        $this->assertDirectoryDoesNotExist(storage_path('app/liveshares/' . $liveshare->id));
    }

    #[DataProvider('apis')]
    public function test_an_upload_that_cannot_be_stored_is_not_added(string $api): void
    {
        $user = User::factory()->create();
        $liveshare = $this->liveshare($user);
        $stored = $this->upload($user, 'a.txt', 'aaa');
        $this->assertSame(201, $this->addFiles($api, $liveshare, $user, [$stored])->status());
        $uploadId = $this->upload($user, 'b.txt', 'bbb');
        $this->app->instance(StorageEncryption::class, new class(app(SettingsService::class)) extends StorageEncryption {
            public function moveUserFile(string $source, string $dest): void
            {
                throw new \RuntimeException('No space left on device');
            }

            public function copyUserFile(string $source, string $dest): void
            {
                throw new \RuntimeException('No space left on device');
            }
        });

        $this->addFiles($api, $liveshare, $user, [$uploadId])->assertStatus(500);

        $this->assertSame(['a.txt'], LiveshareFile::pluck('original_name')->all());
        $this->assertSame(['a.txt'], array_map('basename', glob(storage_path('app/liveshares/' . $liveshare->id) . '/*')));
        $this->assertFileExists(storage_path('app/uploads/' . $uploadId));
    }

    public function test_size_limit_counts_the_content_not_the_encrypted_file(): void
    {
        $this->setEnabled(true);
        $user = User::factory()->create();
        $content = random_bytes(5000);
        $liveshare = $this->liveshare($user, ['max_size_override' => strlen($content)]);

        $this->addFiles(self::WEB, $liveshare, $user, [$this->upload($user, 'a.bin', $content)])->assertCreated();
        $this->assertTrue(StorageEncryption::isEncrypted($this->stored($liveshare, 'a.bin')));

        $liveshare->refresh()->recalculateStats();
        $this->assertSame(strlen($content), (int) $liveshare->size);

        $this->addFiles(self::WEB, $liveshare, $user, [$this->upload($user, 'b.bin', 'x')])->assertStatus(400);
    }

    // ── downloads ───────────────────────────────────────────────────────────

    #[DataProvider('apis')]
    public function test_an_encrypted_file_resumes_with_range(string $api): void
    {
        $this->setEnabled(true);
        $user = User::factory()->create();
        $liveshare = $this->liveshare($user);
        $content = random_bytes(2 * StorageEncryption::CHUNK_SIZE + 10);
        $this->addFiles($api, $liveshare, $user, [$this->upload($user, 'big.bin', $content)])->assertCreated();
        $url = "{$api}/{$liveshare->long_id}/files/{$this->fileId('big.bin')}/download";

        $first = $this->get($url, $this->bearer($user))->assertOk();
        $this->assertSame('bytes', $first->headers->get('Accept-Ranges'));
        $this->assertSame((string) strlen($content), (string) $first->headers->get('Content-Length'));
        $etag = $first->headers->get('ETag');
        $this->assertSame($content, $first->streamedContent());

        $from = StorageEncryption::CHUNK_SIZE - 7;
        $rest = $this->get($url, $this->bearer($user) + ['Range' => "bytes={$from}-", 'If-Range' => $etag]);
        $rest->assertStatus(206);
        $rest->assertHeader('Content-Range', "bytes {$from}-" . (strlen($content) - 1) . '/' . strlen($content));
        $this->assertSame(substr($content, $from), $rest->streamedContent());

        $this->get($url, $this->bearer($user) + ['Range' => 'bytes=' . strlen($content) . '-', 'If-Range' => $etag])->assertStatus(416);
    }

    public function test_a_plain_file_still_resumes_with_range(): void
    {
        $user = User::factory()->create();
        $liveshare = $this->liveshare($user);
        $this->addFiles(self::WEB, $liveshare, $user, [$this->upload($user, 'a.txt', 'abcdefgh')])->assertCreated();

        $response = $this->get(self::WEB . "/{$liveshare->long_id}/files/{$this->fileId('a.txt')}/download", $this->bearer($user) + ['Range' => 'bytes=3-']);

        $response->assertStatus(206);
        $this->assertSame('defgh', $response->streamedContent());
    }

    #[DataProvider('apis')]
    public function test_bulk_download_of_one_encrypted_file_and_of_a_zip(string $api): void
    {
        $user = User::factory()->create();
        $liveshare = $this->liveshare($user);
        $big = random_bytes(StorageEncryption::CHUNK_SIZE + 100);
        $this->setEnabled(true);
        $this->addFiles($api, $liveshare, $user, [$this->upload($user, 'big.bin', $big)])->assertCreated();
        $this->setEnabled(false);
        $this->addFiles($api, $liveshare, $user, [$this->upload($user, 'plain.txt', 'ppp')])->assertCreated();
        $this->assertTrue(StorageEncryption::isEncrypted($this->stored($liveshare, 'big.bin')));
        $this->assertFalse(StorageEncryption::isEncrypted($this->stored($liveshare, 'plain.txt')));

        $one = $this->post("{$api}/{$liveshare->long_id}/files/download", ['fileIds' => [$this->fileId('big.bin')]], $this->bearer($user))->assertOk();
        $this->assertSame($big, $one->streamedContent());

        $zip = $this->post("{$api}/{$liveshare->long_id}/files/download", [], $this->bearer($user))->assertOk();
        $this->assertSame(['big.bin' => $big, 'plain.txt' => 'ppp'], $this->unzip($zip->streamedContent()));
    }

    #[DataProvider('apis')]
    public function test_without_the_key_encrypted_files_are_not_sent(string $api): void
    {
        $this->setEnabled(true);
        $user = User::factory()->create();
        $liveshare = $this->liveshare($user);
        $this->addFiles($api, $liveshare, $user, [$this->upload($user, 'a.txt', 'aaa'), $this->upload($user, 'b.txt', 'bbb')])->assertCreated();
        $this->withoutKey();

        $this->get("{$api}/{$liveshare->long_id}/files/{$this->fileId('a.txt')}/download", $this->bearer($user))->assertNotFound();
        $this->post("{$api}/{$liveshare->long_id}/files/download", ['fileIds' => [$this->fileId('a.txt')]], $this->bearer($user))->assertNotFound();
        $this->post("{$api}/{$liveshare->long_id}/files/download", [], $this->bearer($user))->assertStatus(400);
    }

    // ── thumbnails and tags ─────────────────────────────────────────────────

    #[DataProvider('apis')]
    public function test_thumbnail_of_an_encrypted_file_is_encrypted_and_served_decrypted(string $api): void
    {
        $this->setEnabled(true);
        $user = User::factory()->create();
        $liveshare = $this->liveshare($user);
        $this->addFiles($api, $liveshare, $user, [$this->upload($user, 'pic.png', $this->png(800, 400), 'image/png')])->assertCreated();
        $id = $this->fileId('pic.png');
        $before = $this->thumbWorkDirs();

        $response = $this->get("{$api}/{$liveshare->long_id}/files/{$id}/thumb?size=medium", $this->bearer($user))->assertOk();

        $this->assertSame(600, (new ImageManager(new Driver()))->read($response->getContent())->width());
        $this->assertTrue(StorageEncryption::isEncrypted(storage_path("app/liveshares/thumbs/{$liveshare->id}/{$id}_medium.webp")));
        $this->assertSame($before, $this->thumbWorkDirs(), 'the decrypted copy is removed');

        // From the cache.
        $this->get("{$api}/{$liveshare->long_id}/files/{$id}/thumb?size=medium", $this->bearer($user))->assertOk();

        // The avatar is a thumbnail too.
        $this->get("{$api}/{$liveshare->long_id}/avatar", $this->bearer($user))->assertOk();
        $this->assertTrue(StorageEncryption::isEncrypted(storage_path("app/liveshares/thumbs/{$liveshare->id}/{$id}.webp")));

        $this->withoutKey();
        $this->assertNotSame(200, $this->get("{$api}/{$liveshare->long_id}/files/{$id}/thumb?size=medium", $this->bearer($user))->status());
        $this->assertNotSame(200, $this->get("{$api}/{$liveshare->long_id}/avatar", $this->bearer($user))->status());
    }

    public function test_thumbnail_of_a_plain_file_is_encrypted_when_encryption_is_on(): void
    {
        $user = User::factory()->create();
        $liveshare = $this->liveshare($user);
        $this->addFiles(self::WEB, $liveshare, $user, [$this->upload($user, 'pic.png', $this->png(300, 300), 'image/png')])->assertCreated();
        $id = $this->fileId('pic.png');
        $thumb = storage_path("app/liveshares/thumbs/{$liveshare->id}/{$id}.webp");

        $this->get(self::WEB . "/{$liveshare->long_id}/files/{$id}/thumb", $this->bearer($user))->assertOk();
        $this->assertFalse(StorageEncryption::isEncrypted($thumb), 'plain while encryption is off');

        unlink($thumb);
        $this->setEnabled(true);
        $this->get(self::WEB . "/{$liveshare->long_id}/files/{$id}/thumb", $this->bearer($user))->assertOk();
        $this->assertFalse(StorageEncryption::isEncrypted($this->stored($liveshare, 'pic.png')));
        $this->assertTrue(StorageEncryption::isEncrypted($thumb));
    }

    #[DataProvider('apis')]
    public function test_a_thumbnail_that_failed_is_not_tried_again_for_an_hour(string $api): void
    {
        $user = User::factory()->create();
        $liveshare = $this->liveshare($user);
        $this->addFiles($api, $liveshare, $user, [$this->upload($user, 'pic.png', 'not a png', 'image/png')])->assertCreated();
        $id = $this->fileId('pic.png');
        $marker = storage_path("app/liveshares/thumbs/{$liveshare->id}/{$id}.webp.failed");
        $url = "{$api}/{$liveshare->long_id}/files/{$id}/thumb";

        $this->assertSame(500, $this->get($url, $this->bearer($user))->status());
        $this->assertFileExists($marker);

        file_put_contents($this->stored($liveshare, 'pic.png'), $this->png(300, 300));
        $this->assertSame(500, $this->get($url, $this->bearer($user))->status(), 'not tried again yet');

        touch($marker, time() - 7200);
        $this->get($url, $this->bearer($user))->assertOk();
        $this->assertFileDoesNotExist(storage_path("app/liveshares/thumbs/{$liveshare->id}/{$id}.webp.lock"));
    }

    public function test_a_file_too_large_to_decrypt_gets_no_thumbnail_and_no_orientation(): void
    {
        config(['app.storage_encryption_temp_max_size' => 100]);
        $this->setEnabled(true);
        $user = User::factory()->create();
        $liveshare = $this->liveshare($user);
        $this->addFiles(self::WEB, $liveshare, $user, [$this->upload($user, 'pic.png', $this->png(300, 300), 'image/png')])->assertCreated();
        $id = $this->fileId('pic.png');
        $path = $this->stored($liveshare, 'pic.png');
        $this->assertTrue(StorageEncryption::isEncrypted($path));
        $before = $this->thumbWorkDirs();

        $this->assertSame(500, $this->get(self::WEB . "/{$liveshare->long_id}/files/{$id}/thumb", $this->bearer($user))->status());
        $this->assertFileExists(storage_path("app/liveshares/thumbs/{$liveshare->id}/{$id}.webp.failed"));
        $this->assertNull(app(AutoTaggingService::class)->getOrientationTag($path, 'image/png', 'pic.png'));
        $this->assertSame($before, $this->thumbWorkDirs());

        config(['app.storage_encryption_temp_max_size' => 1048576]);
        $this->assertSame('square', app(AutoTaggingService::class)->getOrientationTag($path, 'image/png', 'pic.png'));
    }

    public function test_stale_work_folders_are_removed(): void
    {
        $stale = sys_get_temp_dir() . '/erugo_thumb_test' . bin2hex(random_bytes(4));
        $fresh = sys_get_temp_dir() . '/erugo_tag_test' . bin2hex(random_bytes(4));
        mkdir($stale . '/sub', 0700, true);
        file_put_contents($stale . '/sub/source.png', 'decrypted');
        file_put_contents($stale . '/source.png', 'decrypted');
        touch($stale, time() - 7200);
        mkdir($fresh, 0700);

        try {
            $this->artisan('remove-stale-work-folders')->assertExitCode(0);

            $this->assertDirectoryDoesNotExist($stale);
            $this->assertDirectoryExists($fresh);
        } finally {
            $this->removeTree($stale);
            $this->removeTree($fresh);
        }
    }

    public function test_auto_tagging_reads_the_content_of_an_encrypted_file(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'erugo-tag');
        file_put_contents($path, $this->png(20, 50));
        app(StorageEncryption::class)->encryptFile($path);
        $before = $this->thumbWorkDirs();

        try {
            $this->assertSame('portrait', app(AutoTaggingService::class)->getOrientationTag($path, 'image/png', 'tall.png'));
            $this->assertSame($before, $this->thumbWorkDirs(), 'the decrypted copy is removed');

            $this->withoutKey();
            $this->assertNull(app(AutoTaggingService::class)->getOrientationTag($path, 'image/png', 'tall.png'));
        } finally {
            unlink($path);
        }
    }

    // ── removal ─────────────────────────────────────────────────────────────

    #[DataProvider('apis')]
    public function test_removing_a_file_and_a_live_share_removes_them_and_their_thumbnails(string $api): void
    {
        $this->setEnabled(true);
        $user = User::factory()->create();
        $liveshare = $this->liveshare($user);
        $this->addFiles($api, $liveshare, $user, [
            $this->upload($user, 'a.png', $this->png(30, 30), 'image/png'),
            $this->upload($user, 'b.png', $this->png(30, 30), 'image/png'),
        ])->assertCreated();
        $a = $this->fileId('a.png');
        $b = $this->fileId('b.png');
        $storedA = $this->stored($liveshare, 'a.png');
        $this->get("{$api}/{$liveshare->long_id}/files/{$a}/thumb", $this->bearer($user))->assertOk();
        $this->get("{$api}/{$liveshare->long_id}/files/{$a}/thumb?size=large", $this->bearer($user))->assertOk();
        $this->get("{$api}/{$liveshare->long_id}/files/{$b}/thumb", $this->bearer($user))->assertOk();
        $thumbs = storage_path('app/liveshares/thumbs/' . $liveshare->id);

        $this->deleteJson("{$api}/{$liveshare->long_id}/files/{$a}", [], $this->bearer($user))->assertOk();

        $this->assertFileDoesNotExist($storedA);
        $this->assertFileDoesNotExist("{$thumbs}/{$a}.webp");
        $this->assertFileDoesNotExist("{$thumbs}/{$a}_large.webp");
        $this->assertFileExists("{$thumbs}/{$b}.webp");

        $this->deleteJson("{$api}/{$liveshare->long_id}", [], $this->bearer($user))->assertOk();

        $this->assertDirectoryDoesNotExist(storage_path('app/liveshares/' . $liveshare->id));
        $this->assertDirectoryDoesNotExist($thumbs);
    }

    // ── commands ────────────────────────────────────────────────────────────

    public function test_encrypt_existing_files_and_decrypt_files_cover_live_shares(): void
    {
        $user = User::factory()->create();
        $liveshare = $this->liveshare($user);
        $ciphertext = $this->ciphertext('secret');
        $this->addFiles(self::WEB, $liveshare, $user, [
            $this->upload($user, 'a.txt', 'aaa'),
            $this->upload($user, 'pic.png', $this->png(30, 30), 'image/png'),
            $this->upload($user, 'copy.bin', $ciphertext),
        ])->assertCreated();
        $this->get(self::WEB . "/{$liveshare->long_id}/files/{$this->fileId('pic.png')}/thumb", $this->bearer($user))->assertOk();
        $thumb = storage_path("app/liveshares/thumbs/{$liveshare->id}/{$this->fileId('pic.png')}.webp");
        $this->assertFalse(StorageEncryption::isEncrypted($thumb));

        $this->artisan('encrypt-existing-files')->assertExitCode(0)->expectsOutputToContain('Encrypted 3 file(s).');

        $this->assertTrue(StorageEncryption::isEncrypted($this->stored($liveshare, 'a.txt')));
        $this->assertTrue(StorageEncryption::isEncrypted($this->stored($liveshare, 'pic.png')));
        $this->assertTrue(StorageEncryption::isEncrypted($thumb));
        $this->assertSame('aaa', $this->get(self::WEB . "/{$liveshare->long_id}/files/{$this->fileId('a.txt')}/download", $this->bearer($user))->streamedContent());

        $this->artisan('decrypt-files')->assertExitCode(1)->expectsOutputToContain('Decrypted 3 file(s).');

        $this->assertSame('aaa', file_get_contents($this->stored($liveshare, 'a.txt')));
        $this->assertFalse(StorageEncryption::isEncrypted($thumb));
        // The uploaded ciphertext stays wrapped, and still downloads as it was.
        $this->assertTrue(StorageEncryption::isEncrypted($this->stored($liveshare, 'copy.bin')));
        $this->assertSame($ciphertext, $this->get(self::WEB . "/{$liveshare->long_id}/files/{$this->fileId('copy.bin')}/download", $this->bearer($user))->streamedContent());
    }
}
