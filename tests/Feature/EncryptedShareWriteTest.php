<?php

namespace Tests\Feature;

use App\Jobs\ComputeFileChecksums;
use App\Jobs\EncryptShareFiles;
use App\Models\File;
use App\Models\ReverseShareInvite;
use App\Models\Setting;
use App\Models\Share;
use App\Models\UploadSession;
use App\Models\User;
use App\Services\SettingsService;
use App\Services\ShareDownloads;
use App\Services\StorageEncryption;
use App\Services\ThumbnailService;
use App\Http\Controllers\Concerns\MovesUploadsIntoShares;
use App\Support\FolderLock;
use App\Support\StoredShareFiles;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Intervention\Image\Drivers\Imagick\Driver;
use Intervention\Image\ImageManager;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;
use ZipArchive;

/**
 * Every way content gets into a share: plain content is encrypted once it
 * is in place when encryption is on, and content that looks like an Erugo
 * ciphertext is wrapped before it is in the share (or refused without a
 * key), so it downloads exactly as it was sent.
 */
class EncryptedShareWriteTest extends TestCase
{
    use RefreshDatabase;

    private const HOOK_KEY = 'test-hook-key';

    /** Upload ids this test wrote into storage/app/uploads. */
    private array $uploads = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Mail::fake();
        $this->seed();
        config(['app.storage_encryption_key' => base64_encode(str_repeat('W', 32))]);
        config(['services.tusd.hook_secret' => self::HOOK_KEY]);
        Setting::where('key', 'allow_reverse_shares')->update(['value' => 'true']);
        Setting::whereIn('key', ['emails_share_deleted_enabled', 'emails_share_downloaded_enabled'])->update(['value' => 'false']);
        $this->setEnabled(false);
    }

    protected function tearDown(): void
    {
        foreach (Share::all() as $share) {
            $this->removeTree($share->folderPath());
            $this->removeTree($share->folderPath() . '.zip');
            $this->removeTree(storage_path('app/shares/thumbs/' . $share->id));
        }
        foreach ($this->uploads as $uploadId) {
            foreach (['', '.info', '_extracted'] as $suffix) {
                $this->removeTree(storage_path('app/uploads/' . $uploadId . $suffix));
            }
        }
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

    private function user(): User
    {
        return User::factory()->create();
    }

    private function bearer(User $user): array
    {
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();
        $this->app['tymon.jwt.auth']->unsetToken();

        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user->fresh())];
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
    private function upload(User $user, string $name, string $content): string
    {
        $uploadId = $this->uploads[] = bin2hex(random_bytes(8));
        @mkdir(storage_path('app/uploads'), 0755, true);
        file_put_contents(storage_path('app/uploads/' . $uploadId), $content);
        file_put_contents(storage_path('app/uploads/' . $uploadId . '.info'), '{}');

        $file = File::create([
            'name' => $name,
            'original_name' => $name,
            'size' => strlen($content),
            'type' => 'application/octet-stream',
            'temp_path' => 'uploads/' . $uploadId,
            'storage_id' => (string) Str::uuid(),
        ]);
        UploadSession::create([
            'upload_id' => $uploadId,
            'user_id' => $user->id,
            'filename' => $name,
            'filesize' => strlen($content),
            'filetype' => 'application/octet-stream',
            'total_chunks' => 1,
            'chunks_received' => 1,
            'status' => 'complete',
            'file_id' => $file->id,
        ]);

        return $uploadId;
    }

    /** A bundle upload of $files (path => content), run through post-finish. */
    private function bundle(User $user, array $files): string
    {
        $uploadId = $this->uploads[] = bin2hex(random_bytes(8));
        $zipPath = storage_path('app/uploads/' . $uploadId);
        @mkdir(dirname($zipPath), 0755, true);

        $manifest = [];
        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($files as $path => $content) {
            $zip->addFromString($path, $content);
            $manifest[] = ['path' => $path, 'originalName' => basename($path), 'size' => strlen($content), 'type' => 'application/octet-stream'];
        }
        $zip->addFromString('__erugo_manifest__.json', json_encode(['files' => $manifest]));
        $zip->close();

        UploadSession::create([
            'upload_id' => $uploadId,
            'user_id' => $user->id,
            'filename' => 'bundle.zip',
            'filesize' => filesize($zipPath),
            'filetype' => 'application/zip',
            'total_chunks' => 1,
            'chunks_received' => 0,
            'status' => 'pending',
        ]);

        $this->postJson('/api/tusd-hooks', [
            'Type' => 'post-finish',
            'Event' => [
                'Upload' => ['ID' => $uploadId, 'Size' => filesize($zipPath), 'MetaData' => ['filename' => 'bundle.zip', 'isBundle' => 'true']],
                'HTTPRequest' => ['Header' => ['Authorization' => ['Bearer ' . JWTAuth::fromUser($user)]]],
            ],
        ], ['Hook-Secret' => self::HOOK_KEY])->assertOk();
        $this->assertSame('complete', UploadSession::where('upload_id', $uploadId)->value('status'));

        return $uploadId;
    }

    private function createShare(User $user, array $uploadIds)
    {
        return $this->postJson('/api/uploads/create-share-from-uploads', [
            'upload_id' => $uploadIds[0],
            'uploadIds' => $uploadIds,
            'name' => 'New share',
            'expiry_date' => Carbon::now()->addDays(3)->toIso8601String(),
        ], $this->bearer($user));
    }

    private function createShareThroughApp(User $user, array $uploadIds)
    {
        return $this->postJson('/api/app/v1/uploads/create-share', [
            'upload_ids' => $uploadIds,
            'name' => 'New share',
        ], $this->bearer($user));
    }

    private function path(Share $share, string $name): string
    {
        $file = $share->files()->where('name', $name)->firstOrFail();

        return $share->folderPath() . '/' . ($file->full_path ? $file->full_path . '/' : '') . $name;
    }

    private function downloadFile(Share $share, string $relative): string
    {
        return $this->get("/api/shares/{$share->long_id}/download/file/{$relative}")->assertOk()->streamedContent();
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

    // ── web upload ──────────────────────────────────────────────────────────

    public function test_web_upload_is_encrypted_when_encryption_is_on(): void
    {
        $this->setEnabled(true);
        $user = $this->user();
        $big = random_bytes(StorageEncryption::CHUNK_SIZE + 100);

        $this->createShare($user, [$this->upload($user, 'a.txt', 'aaa'), $this->upload($user, 'big.bin', $big)])->assertOk();

        $share = Share::sole();
        foreach (['a.txt', 'big.bin'] as $name) {
            $this->assertTrue(StorageEncryption::isEncrypted($this->path($share, $name)), $name);
        }
        $this->assertSame('aaa', $this->downloadFile($share, 'a.txt'));
        $this->assertSame(['a.txt' => 'aaa', 'big.bin' => $big], $this->unzip($this->get("/api/shares/{$share->long_id}/download")->streamedContent()));

        // The CRC32s were worked out while encrypting.
        $this->assertSame(hexdec(hash('crc32b', 'aaa')), (int) $share->files()->where('name', 'a.txt')->value('crc32'));
        $this->assertSame(hexdec(hash('crc32b', $big)), (int) $share->files()->where('name', 'big.bin')->value('crc32'));
        foreach ($this->uploads as $uploadId) {
            $this->assertFileDoesNotExist(storage_path('app/uploads/' . $uploadId));
        }
    }

    public function test_web_upload_stays_plain_when_encryption_is_off(): void
    {
        $user = $this->user();

        $this->createShare($user, [$this->upload($user, 'a.txt', 'aaa')])->assertOk();

        $this->assertStringEqualsFile($this->path(Share::sole(), 'a.txt'), 'aaa');
    }

    public function test_web_upload_of_a_ciphertext_is_wrapped_and_comes_back_as_sent(): void
    {
        $user = $this->user();
        $stolen = $this->ciphertext('the secret');

        $this->createShare($user, [$this->upload($user, 'stolen.bin', $stolen), $this->upload($user, 'b.txt', 'bbb')])->assertOk();

        $share = Share::sole();
        $path = $this->path($share, 'stolen.bin');
        $this->assertNotSame($stolen, file_get_contents($path));
        $this->assertSame(strlen($stolen), StorageEncryption::plainSize($path));
        $this->assertSame($stolen, $this->downloadFile($share, 'stolen.bin'));
        $this->assertSame(['b.txt' => 'bbb', 'stolen.bin' => $stolen], $this->unzip($this->get("/api/shares/{$share->long_id}/download")->streamedContent()));
        $this->assertStringEqualsFile($this->path($share, 'b.txt'), 'bbb');
        $this->assertSame(hexdec(hash('crc32b', $stolen)), (int) $share->files()->where('name', 'stolen.bin')->value('crc32'));

        // Encrypting the share afterwards doesn't wrap it a second time.
        $this->setEnabled(true);
        (new EncryptShareFiles($share->id))->handle(app(StorageEncryption::class));
        $this->assertSame($stolen, $this->downloadFile($share, 'stolen.bin'));
        $this->assertSame('bbb', $this->downloadFile($share, 'b.txt'));
    }

    public function test_web_upload_of_a_ciphertext_without_a_key_is_refused(): void
    {
        $user = $this->user();
        $stolen = $this->ciphertext('the secret');
        $uploadId = $this->upload($user, 'stolen.bin', $stolen);
        $this->withoutKey();

        $this->createShare($user, [$uploadId])->assertStatus(422);

        $this->assertSame(0, Share::count());
        $this->assertStringEqualsFile(storage_path('app/uploads/' . $uploadId), $stolen);
    }

    public function test_bundle_upload_is_encrypted_and_a_ciphertext_in_it_is_wrapped(): void
    {
        $this->setEnabled(true);
        $user = $this->user();
        $stolen = $this->ciphertext('the secret');

        $this->createShare($user, [$this->bundle($user, ['dir/a.txt' => 'aaa', 'stolen.bin' => $stolen])])->assertOk();

        $share = Share::sole();
        $this->assertTrue(StorageEncryption::isEncrypted($this->path($share, 'a.txt')));
        $this->assertSame('aaa', $this->downloadFile($share, 'dir/a.txt'));
        $this->assertSame($stolen, $this->downloadFile($share, 'stolen.bin'));
    }

    public function test_bundle_with_a_ciphertext_and_no_key_is_refused(): void
    {
        $user = $this->user();
        $stolen = $this->ciphertext('the secret');
        $uploadId = $this->bundle($user, ['a.txt' => 'aaa', 'stolen.bin' => $stolen]);
        $this->withoutKey();

        $this->createShare($user, [$uploadId])->assertStatus(422);
        $this->assertSame(0, Share::count());
    }

    // ── app API ─────────────────────────────────────────────────────────────

    public function test_app_upload_is_encrypted_and_a_ciphertext_is_wrapped(): void
    {
        $this->setEnabled(true);
        $user = $this->user();
        $stolen = $this->ciphertext('the secret');

        $this->createShareThroughApp($user, [$this->upload($user, 'a.txt', 'aaa'), $this->upload($user, 'stolen.bin', $stolen)])
            ->assertSuccessful();

        $share = Share::sole();
        $this->assertTrue(StorageEncryption::isEncrypted($this->path($share, 'a.txt')));
        $this->assertSame('aaa', $this->downloadFile($share, 'a.txt'));
        $this->assertSame($stolen, $this->downloadFile($share, 'stolen.bin'));
    }

    public function test_app_upload_of_a_ciphertext_without_a_key_is_refused(): void
    {
        $user = $this->user();
        $uploadId = $this->upload($user, 'stolen.bin', $this->ciphertext('the secret'));
        $this->withoutKey();

        $this->createShareThroughApp($user, [$uploadId])->assertStatus(422)->assertJsonPath('code', 'FILE_REFUSED');
        $this->assertSame(0, Share::count());
    }

    // ── reverse share guest ─────────────────────────────────────────────────

    public function test_guest_upload_of_a_ciphertext_is_wrapped(): void
    {
        // The invite email goes through the queue.
        \Illuminate\Support\Facades\Queue::fake();
        $sender = User::createAccount(['name' => 'Sender', 'email' => 'sender@example.com', 'password' => 'password'], ['active' => true]);
        $this->actingAs($sender, 'api')->postJson('/api/reverse-shares/invite', [
            'recipient_name' => 'Guest',
            'recipient_email' => 'guest@example.com',
        ])->assertSuccessful();
        $guest = User::findOrFail(ReverseShareInvite::firstOrFail()->guest_user_id);
        $stolen = $this->ciphertext('the secret');

        $this->createShare($guest, [$this->upload($guest, 'stolen.bin', $stolen)])->assertOk();

        $path = $this->path(Share::sole(), 'stolen.bin');
        $this->assertNotSame($stolen, file_get_contents($path));
        $this->assertSame($stolen, stream_get_contents(app(StorageEncryption::class)->openStream($path)));
    }

    // ── adding and replacing files ──────────────────────────────────────────

    private function existingShare(User $owner, array $files): Share
    {
        $longId = 'share-' . Str::random(8);
        $share = Share::create([
            'user_id' => $owner->id,
            'name' => 'Existing',
            'path' => $owner->id . '/' . $longId,
            'long_id' => $longId,
            'size' => array_sum(array_map('strlen', $files)),
            'file_count' => count($files),
            'expires_at' => Carbon::now()->addDays(7),
            'status' => 'ready',
        ]);
        @mkdir($share->folderPath(), 0755, true);
        foreach ($files as $name => $content) {
            file_put_contents($share->folderPath() . '/' . $name, $content);
            File::create([
                'name' => $name,
                'original_name' => $name,
                'size' => strlen($content),
                'type' => 'text/plain',
                'share_id' => $share->id,
                'storage_id' => (string) Str::uuid(),
            ]);
        }

        return $share;
    }

    public function test_added_files_are_encrypted_and_a_ciphertext_is_wrapped(): void
    {
        $user = $this->user();
        $share = $this->existingShare($user, ['a.txt' => 'aaa']);
        $this->setEnabled(true);
        $stolen = $this->ciphertext('the secret');

        $this->postJson("/api/shares/{$share->id}/add-files", [
            'uploadIds' => [$this->upload($user, 'b.txt', 'bbb'), $this->upload($user, 'stolen.bin', $stolen)],
        ], $this->bearer($user))->assertOk();

        $this->assertTrue(StorageEncryption::isEncrypted($this->path($share, 'b.txt')));
        $this->assertSame('bbb', $this->downloadFile($share, 'b.txt'));
        $this->assertSame($stolen, $this->downloadFile($share, 'stolen.bin'));
        // Files that were there before are encrypted too.
        $this->assertTrue(StorageEncryption::isEncrypted($this->path($share, 'a.txt')));
        $this->assertSame('aaa', $this->downloadFile($share, 'a.txt'));
    }

    public function test_adding_a_ciphertext_without_a_key_is_refused(): void
    {
        $user = $this->user();
        $share = $this->existingShare($user, ['a.txt' => 'aaa']);
        $uploadId = $this->upload($user, 'stolen.bin', $this->ciphertext('the secret'));
        $this->withoutKey();

        $this->postJson("/api/shares/{$share->id}/add-files", ['uploadIds' => [$uploadId]], $this->bearer($user))
            ->assertStatus(422);
        $this->assertSame(1, $share->files()->count());
    }

    public function test_replacement_is_encrypted_and_a_ciphertext_is_wrapped(): void
    {
        $user = $this->user();
        $share = $this->existingShare($user, ['a.txt' => 'aaa']);
        $this->setEnabled(true);

        $this->postJson("/api/shares/{$share->id}/replace-file", ['uploadIds' => [$this->upload($user, 'b.txt', 'bbb')]], $this->bearer($user))
            ->assertOk();
        $this->assertTrue(StorageEncryption::isEncrypted($this->path($share, 'b.txt')));
        $this->assertSame('bbb', $this->downloadFile($share, 'b.txt'));

        $this->setEnabled(false);
        $stolen = $this->ciphertext('the secret');
        $this->postJson("/api/shares/{$share->id}/replace-file", ['uploadIds' => [$this->upload($user, 'stolen.bin', $stolen)]], $this->bearer($user))
            ->assertOk();
        $this->assertSame($stolen, $this->downloadFile($share, 'stolen.bin'));
    }

    public function test_replacing_with_a_ciphertext_without_a_key_is_refused_and_keeps_the_old_file(): void
    {
        $user = $this->user();
        $share = $this->existingShare($user, ['a.txt' => 'aaa']);
        $uploadId = $this->upload($user, 'stolen.bin', $this->ciphertext('the secret'));
        $this->withoutKey();

        $this->postJson("/api/shares/{$share->id}/replace-file", ['uploadIds' => [$uploadId]], $this->bearer($user))
            ->assertStatus(422);
        $this->assertSame('aaa', $this->downloadFile($share, 'a.txt'));
    }

    // ── a file that can't be stored ─────────────────────────────────────────

    /** Moving an upload into place fails, as on a full disk. */
    private function failingMoves(): void
    {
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
    }

    public function test_a_replacement_that_cannot_be_stored_keeps_the_old_file(): void
    {
        $user = $this->user();
        $share = $this->existingShare($user, ['a.txt' => 'aaa']);
        $uploadId = $this->upload($user, 'b.txt', 'bbb');
        $this->failingMoves();

        $this->postJson("/api/shares/{$share->id}/replace-file", ['uploadIds' => [$uploadId]], $this->bearer($user))
            ->assertStatus(500);

        $this->assertSame(['a.txt'], $share->files()->pluck('name')->all());
        $this->assertSame('aaa', $this->downloadFile($share, 'a.txt'));
        $this->assertNull(File::where('name', 'b.txt')->value('share_id'));
        $this->assertFileExists(storage_path('app/uploads/' . $uploadId));
        $this->assertSame([], glob($share->folderPath() . '/*.part-*'));
    }

    public function test_an_added_file_that_cannot_be_stored_keeps_the_file_of_that_name(): void
    {
        $user = $this->user();
        $share = $this->existingShare($user, ['a.txt' => 'aaa']);
        $uploadId = $this->upload($user, 'a.txt', 'new');
        $this->failingMoves();

        $this->postJson("/api/shares/{$share->id}/add-files", ['uploadIds' => [$uploadId]], $this->bearer($user))
            ->assertStatus(500);

        $this->assertSame(1, $share->files()->count());
        $this->assertSame('aaa', $this->downloadFile($share, 'a.txt'));

        // Once it can be stored, it replaces the old one.
        $this->app->forgetInstance(StorageEncryption::class);
        $this->postJson("/api/shares/{$share->id}/add-files", ['uploadIds' => [$uploadId]], $this->bearer($user))
            ->assertOk();
        $this->assertSame(1, $share->files()->count());
        $this->assertSame('new', $this->downloadFile($share, 'a.txt'));
    }

    public function test_a_share_whose_file_cannot_be_stored_is_not_created(): void
    {
        $user = $this->user();
        $web = $this->upload($user, 'a.txt', 'aaa');
        $app = $this->upload($user, 'b.txt', 'bbb');
        $this->failingMoves();

        $this->createShare($user, [$web])->assertStatus(500);
        $this->createShareThroughApp($user, [$app])->assertStatus(500)->assertJsonPath('code', 'FILE_NOT_STORED');

        $this->assertSame(0, Share::count());
        $this->assertSame(0, File::whereNotNull('share_id')->count());
        $this->assertFileExists(storage_path('app/uploads/' . $web));
        $this->assertFileExists(storage_path('app/uploads/' . $app));
    }

    /** placeUpload() of the controllers, to call directly. */
    private function placer(): object
    {
        return new class {
            use MovesUploadsIntoShares;

            public function place(string $source, string $folder, \Closure $place): bool
            {
                return $this->placeUpload($source, $folder, $place);
            }
        };
    }

    public function test_an_upload_that_cannot_be_put_in_place_is_kept_and_wrapped_once_when_tried_again(): void
    {
        $user = $this->user();
        $share = $this->existingShare($user, ['a.txt' => 'aaa']);
        $folder = $share->folderPath();
        $stolen = $this->ciphertext('the secret');
        $source = storage_path('app/uploads/' . $this->upload($user, 'stolen.bin', $stolen));

        // The lock is taken, but the rename fails.
        $this->assertFalse($this->placer()->place($source, $folder, fn (string $tmp) => false));
        $this->assertSame($stolen, file_get_contents($source));
        $this->assertSame([], glob($folder . '/*.part-*'));

        $this->assertTrue($this->placer()->place($source, $folder, fn (string $tmp) => rename($tmp, $folder . '/stolen.bin')));
        $this->assertFileDoesNotExist($source);
        $stream = app(StorageEncryption::class)->openStream($folder . '/stolen.bin');
        $this->assertSame($stolen, stream_get_contents($stream), 'wrapped once');
        fclose($stream);
    }

    public function test_an_upload_being_put_in_place_is_not_taken_for_a_stale_temporary_file(): void
    {
        $user = $this->user();
        $share = $this->existingShare($user, ['a.txt' => 'aaa']);
        $source = storage_path('app/uploads/' . $this->upload($user, 'b.txt', 'bbb'));
        touch($source, time() - 7200);
        $stale = null;

        $this->placer()->place($source, $share->folderPath(), function (string $tmp) use (&$stale, $share) {
            $stale = (new StoredShareFiles(dirname($share->folderPath(), 2)))->staleTemporaryFiles();
            return rename($tmp, $share->folderPath() . '/b.txt');
        });

        $this->assertSame([], $stale);
        $this->assertStringEqualsFile($share->folderPath() . '/b.txt', 'bbb');
    }

    public function test_after_a_partial_failure_the_uploads_put_in_place_are_done_with(): void
    {
        $user = $this->user();
        $share = $this->existingShare($user, ['a.txt' => 'aaa']);
        $first = $this->upload($user, 'b.txt', 'bbb');
        $second = $this->upload($user, 'c.txt', 'ccc');
        // Something in the way of the second one.
        mkdir($share->folderPath() . '/c.txt/x', 0755, true);

        $this->postJson("/api/shares/{$share->id}/add-files", ['uploadIds' => [$first, $second]], $this->bearer($user))
            ->assertStatus(500);
        $this->assertFalse(UploadSession::where('upload_id', $first)->exists());
        $this->assertTrue(UploadSession::where('upload_id', $second)->exists());
        $this->assertFileExists(storage_path('app/uploads/' . $second));
        $this->assertSame('bbb', $this->downloadFile($share, 'b.txt'));

        $this->removeTree($share->folderPath() . '/c.txt');
        $this->postJson("/api/shares/{$share->id}/add-files", ['uploadIds' => [$second]], $this->bearer($user))
            ->assertOk();
        $this->assertSame(['a.txt', 'b.txt', 'c.txt'], $share->files()->orderBy('name')->pluck('name')->all());
        $this->assertSame('ccc', $this->downloadFile($share, 'c.txt'));
    }

    // ── folder locks ────────────────────────────────────────────────────────

    public function test_unused_folder_locks_are_removed_and_held_ones_kept(): void
    {
        $user = $this->user();
        $kept = $this->existingShare($user, ['a.txt' => 'aaa']);
        $gone = $this->existingShare($user, ['b.txt' => 'bbb']);
        $held = $this->existingShare($user, ['c.txt' => 'ccc']);
        foreach ([$kept, $gone, $held] as $share) {
            FolderLock::hold([$share->folderPath()], fn () => null);
        }
        $locks = [FolderLock::lockPath($kept->folderPath()), FolderLock::lockPath($gone->folderPath()), FolderLock::lockPath($held->folderPath())];
        $this->removeTree($gone->folderPath());
        $this->removeTree($held->folderPath());

        // Another process holds the lock of a removed folder.
        $process = proc_open([PHP_BINARY, '-r', '$h = fopen($argv[1], "r"); flock($h, LOCK_EX); echo "locked\n"; usleep(1500000);', $locks[2]], [1 => ['pipe', 'w']], $pipes);
        $this->assertSame("locked\n", fgets($pipes[1]));
        try {
            $this->artisan('remove-unused-folder-locks')->assertExitCode(0);
        } finally {
            fclose($pipes[1]);
            proc_close($process);
        }

        $this->assertFileExists($locks[0]);
        $this->assertFileDoesNotExist($locks[1]);
        $this->assertFileExists($locks[2]);
        @unlink($locks[2]);
        @unlink($locks[0]);
    }

    /** A storage folder of its own, for $work; removed afterwards. */
    private function withOwnStorage(\Closure $work): void
    {
        $root = sys_get_temp_dir() . '/erugo-locks-' . bin2hex(random_bytes(4));
        mkdir($root . '/app/shares/one', 0755, true);
        mkdir($root . '/app/shares/two', 0755, true);
        $this->app->useStoragePath($root);
        try {
            $work($root);
        } finally {
            $this->removeTree($root);
        }
    }

    public function test_folder_locks_are_private_and_never_follow_a_symbolic_link(): void
    {
        $this->withOwnStorage(function (string $root) {
            $umask = umask(022);
            try {
                FolderLock::hold([$root . '/app/shares/one'], fn () => null);
            } finally {
                umask($umask);
            }
            $lock = FolderLock::lockPath($root . '/app/shares/one');
            clearstatcache();
            $this->assertSame(0, fileperms(dirname($lock)) & 0777 & ~0770, 'folder 0770 at most');
            $this->assertSame(0, fileperms($lock) & 0777 & ~0660, 'lock file 0660 at most');
            $this->assertSame($root . '/app/shares/one', file_get_contents($lock));

            // A lock file replaced by a link to some other file.
            $target = $root . '/target';
            file_put_contents($target, 'keep');
            unlink($lock);
            symlink($target, $lock);
            $this->assertThrows(fn () => FolderLock::hold([$root . '/app/shares/one'], fn () => null), \RuntimeException::class);
            $this->assertStringEqualsFile($target, 'keep');

            // The lock folder itself a link.
            $this->removeTree(dirname($lock));
            mkdir($root . '/elsewhere');
            symlink($root . '/elsewhere', dirname($lock));
            $this->assertThrows(fn () => FolderLock::hold([$root . '/app/shares/two'], fn () => null), \RuntimeException::class);
            $this->assertSame([], array_values(array_diff(scandir($root . '/elsewhere'), ['.', '..'])));
        });
    }

    public function test_root_does_not_lock_when_storage_belongs_to_another_user(): void
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            $this->markTestSkipped('Needs to run as root');
        }
        $this->withOwnStorage(function (string $root) {
            chown($root, 65534);

            $this->assertThrows(fn () => FolderLock::hold([$root . '/app/shares/one'], fn () => null), \RuntimeException::class, 'run this as');
            $this->assertDirectoryDoesNotExist($root . '/framework/locks');
        });
    }

    public function test_the_owner_of_storage_locks_even_a_lock_file_it_cannot_write(): void
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            $this->markTestSkipped('Needs to run as root, to become another user');
        }
        $this->withOwnStorage(function (string $root) {
            exec('chown -R 65534 ' . escapeshellarg($root));
            $script = '
                require $argv[1] . "/vendor/autoload.php";
                $app = require $argv[1] . "/bootstrap/app.php";
                $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
                $app->useStoragePath($argv[2]);
                posix_setgid(65534);
                posix_setuid(65534);
                try {
                    echo App\Support\FolderLock::hold([$argv[2] . "/app/shares/one", $argv[2] . "/app/shares/two"], fn () => "held");
                } catch (Throwable $e) {
                    echo $e->getMessage();
                }
            ';
            $run = function () use ($script, $root): string {
                $process = proc_open([PHP_BINARY, '-r', $script, base_path(), $root], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                $output = stream_get_contents($pipes[1]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);

                return $output;
            };

            $this->assertSame('held', $run());
            // Root may look at it, not lock it.
            foreach (glob($root . '/framework/locks/folder-*.lock') as $lock) {
                chmod($lock, 0440);
            }
            $this->assertSame('held', $run(), 'opened for reading');
        });
    }

    public function test_an_encrypted_thumbnail_leaves_no_folder_lock_behind(): void
    {
        $user = $this->user();
        $png = (string) (new ImageManager(new Driver()))->create(400, 200)->fill('00ff00')->toPng();
        $share = $this->existingShare($user, ['photo.png' => $png]);
        $file = $share->files()->first();
        $file->update(['type' => 'image/png']);
        $this->setEnabled(true);
        $before = glob(storage_path('framework/locks/*.lock')) ?: [];

        $this->assertNotNull(app(ThumbnailService::class)->shareFileThumbnail($share, $file->fresh()));

        $this->assertSame($before, glob(storage_path('framework/locks/*.lock')) ?: []);
    }

    /**
     * Run $work while another process holds the lock of $folder for a
     * second, and return how long $work took.
     */
    private function whileFolderIsLocked(string $folder, \Closure $work): float
    {
        $process = proc_open(
            [PHP_BINARY, '-r', '$h = fopen($argv[1], "c"); flock($h, LOCK_EX); echo "locked\n"; usleep(1000000);', FolderLock::lockPath($folder)],
            [1 => ['pipe', 'w']],
            $pipes
        );
        $this->assertSame("locked\n", fgets($pipes[1]));
        try {
            $start = microtime(true);
            $work();

            return microtime(true) - $start;
        } finally {
            fclose($pipes[1]);
            proc_close($process);
        }
    }

    public function test_encryption_waits_for_the_folder_lock_before_swapping_the_file_in(): void
    {
        $share = $this->existingShare($this->user(), ['a.txt' => 'aaa']);
        $path = $this->path($share, 'a.txt');

        $took = $this->whileFolderIsLocked($share->folderPath(), fn () => app(StorageEncryption::class)->encryptFile($path));

        $this->assertGreaterThan(0.8, $took);
        $this->assertTrue(StorageEncryption::isEncrypted($path));
    }

    public function test_adding_a_file_waits_for_the_folder_lock(): void
    {
        $user = $this->user();
        $share = $this->existingShare($user, ['a.txt' => 'aaa']);
        $uploadId = $this->upload($user, 'a.txt', 'new');

        $took = $this->whileFolderIsLocked($share->folderPath(), fn () => $this->postJson("/api/shares/{$share->id}/add-files", ['uploadIds' => [$uploadId]], $this->bearer($user))->assertOk());

        $this->assertGreaterThan(0.8, $took);
        $this->assertSame('new', $this->downloadFile($share, 'a.txt'));
    }

    public function test_hard_links_in_two_folders_are_locked_in_one_order(): void
    {
        $user = $this->user();
        $first = $this->existingShare($user, ['a.txt' => 'aaa']);
        $second = $this->existingShare($user, ['b.txt' => 'bbb']);
        link($this->path($first, 'a.txt'), $second->folderPath() . '/a.txt');

        // Locked in either order by the caller, the encryption gets them.
        FolderLock::hold([$second->folderPath(), $first->folderPath()], fn () => app(StorageEncryption::class)->encryptFile($this->path($first, 'a.txt'), [$second->folderPath() . '/a.txt']));

        clearstatcache();
        $this->assertSame(fileinode($this->path($first, 'a.txt')), fileinode($second->folderPath() . '/a.txt'));
        $this->assertTrue(StorageEncryption::isEncrypted($second->folderPath() . '/a.txt'));
    }

    // ── clones and hard links ───────────────────────────────────────────────

    public function test_a_clone_keeps_sharing_its_files_once_encrypted(): void
    {
        $user = $this->user();
        $share = $this->existingShare($user, ['a.txt' => 'aaa', 'b.txt' => 'bbb']);
        $this->postJson("/api/shares/{$share->id}/clone", [], $this->bearer($user))->assertOk();
        $clone = Share::where('id', '!=', $share->id)->sole();
        $this->assertSame(fileinode($this->path($share, 'a.txt')), fileinode($this->path($clone, 'a.txt')));

        $this->setEnabled(true);
        (new EncryptShareFiles($clone->id))->handle(app(StorageEncryption::class));

        foreach (['a.txt', 'b.txt'] as $name) {
            $original = $this->path($share, $name);
            $copy = $this->path($clone, $name);
            $this->assertTrue(StorageEncryption::isEncrypted($original), $name);
            clearstatcache();
            $this->assertSame(fileinode($original), fileinode($copy), "$name is still one file");
        }
        $this->assertSame('aaa', $this->downloadFile($share, 'a.txt'));
        $this->assertSame('bbb', $this->downloadFile($clone, 'b.txt'));

        // Running it again, or on the other share, changes nothing.
        $before = file_get_contents($this->path($share, 'a.txt'));
        (new EncryptShareFiles($share->id))->handle(app(StorageEncryption::class));
        (new EncryptShareFiles($clone->id))->handle(app(StorageEncryption::class));
        $this->assertSame($before, file_get_contents($this->path($share, 'a.txt')));
        $this->assertSame('aaa', $this->downloadFile($clone, 'a.txt'));
    }

    public function test_cloning_with_encryption_on_encrypts_both_shares_files(): void
    {
        $user = $this->user();
        $share = $this->existingShare($user, ['a.txt' => 'aaa']);
        $this->setEnabled(true);

        $this->postJson("/api/shares/{$share->id}/clone", [], $this->bearer($user))->assertOk();

        $clone = Share::where('id', '!=', $share->id)->sole();
        $this->assertTrue(StorageEncryption::isEncrypted($this->path($share, 'a.txt')));
        $this->assertSame(fileinode($this->path($share, 'a.txt')), fileinode($this->path($clone, 'a.txt')));
        $this->assertSame('aaa', $this->downloadFile($clone, 'a.txt'));
    }

    public function test_a_name_replaced_meanwhile_is_left_alone(): void
    {
        $user = $this->user();
        $share = $this->existingShare($user, ['a.txt' => 'aaa']);
        $other = $share->folderPath() . '/other.txt';
        link($this->path($share, 'a.txt'), $other);
        // The other name now points at another file.
        unlink($other);
        file_put_contents($other, 'new content');

        app(StorageEncryption::class)->encryptFile($this->path($share, 'a.txt'), [$other]);

        $this->assertStringEqualsFile($other, 'new content');
        $this->assertTrue(StorageEncryption::isEncrypted($this->path($share, 'a.txt')));
    }

    public function test_an_old_zip_does_not_link_a_plain_sibling_when_encryption_is_on(): void
    {
        $user = $this->user();
        $share = $this->existingShare($user, ['a.txt' => 'aaa']);
        $storageId = $share->files()->value('storage_id');

        // A clone that is still packed in a zip, made before.
        $longId = 'share-' . Str::random(8);
        $clone = Share::create([
            'user_id' => $user->id, 'name' => 'Old clone', 'path' => $user->id . '/' . $longId, 'long_id' => $longId,
            'size' => 3, 'file_count' => 1, 'expires_at' => Carbon::now()->addDays(7), 'status' => 'ready',
        ]);
        File::create(['name' => 'a.txt', 'original_name' => 'a.txt', 'size' => 3, 'type' => 'text/plain', 'share_id' => $clone->id, 'storage_id' => $storageId]);
        $zip = new ZipArchive();
        $zip->open($clone->folderPath() . '.zip', ZipArchive::CREATE);
        $zip->addFromString('a.txt', 'aaa');
        $zip->close();

        $this->setEnabled(true);
        $this->assertTrue($clone->unpackZip());

        $this->assertTrue(StorageEncryption::isEncrypted($this->path($clone, 'a.txt')));
        $this->assertSame('aaa', $this->downloadFile($clone, 'a.txt'));
    }

    // ── reading while a file is being encrypted ─────────────────────────────

    public function test_a_stream_opened_before_encryption_keeps_reading_the_content(): void
    {
        // Outside the project folder: a Windows bind mount doesn't keep a
        // renamed-over file readable through an open handle.
        $content = random_bytes(3 * StorageEncryption::CHUNK_SIZE);
        $path = tempnam(sys_get_temp_dir(), 'erugo-open');
        file_put_contents($path, $content);

        $stream = app(StorageEncryption::class)->openStream($path);
        $first = fread($stream, 1000);
        app(StorageEncryption::class)->encryptFile($path);
        $rest = stream_get_contents($stream);
        fclose($stream);

        $this->assertSame($content, $first . $rest);
        $this->assertTrue(StorageEncryption::isEncrypted($path));
        unlink($path);
    }

    public function test_a_zip_planned_before_its_files_are_encrypted_still_has_their_content(): void
    {
        $user = $this->user();
        $share = $this->existingShare($user, ['a.txt' => 'aaa', 'b.txt' => 'bbb']);
        $plan = app(ShareDownloads::class)->plan($share, $share->files()->get());

        $this->setEnabled(true);
        (new EncryptShareFiles($share->id))->handle(app(StorageEncryption::class));

        $response = $this->createTestResponse(($plan['respond'])(Request::create('/'), '"x"'), Request::create('/'));
        $this->assertSame(['a.txt' => 'aaa', 'b.txt' => 'bbb'], $this->unzip($response->streamedContent()));
    }

    public function test_a_file_download_answered_before_encryption_sends_the_content(): void
    {
        // Outside the project folder, as above.
        $root = sys_get_temp_dir() . '/erugo-storage-' . bin2hex(random_bytes(4));
        $this->app->useStoragePath($root);
        $content = random_bytes(2 * StorageEncryption::CHUNK_SIZE + 10);
        $share = $this->existingShare($this->user(), ['a.bin' => $content]);
        $path = $this->path($share, 'a.bin');

        try {
            $plan = app(ShareDownloads::class)->plan($share, $share->files()->get());
            $whole = $this->createTestResponse(($plan['respond'])(Request::create('/'), '"x"'), Request::create('/'));
            $rangeRequest = Request::create('/', 'GET', server: ['HTTP_RANGE' => 'bytes=100-199']);
            $range = $this->createTestResponse(($plan['respond'])($rangeRequest, '"x"'), $rangeRequest);
            $loose = $this->createTestResponse(app(ShareDownloads::class)->looseFileResponse(Request::create('/'), $path, 'a.bin', null), Request::create('/'));

            app(StorageEncryption::class)->encryptFile($path);
            $this->assertTrue(StorageEncryption::isEncrypted($path));

            $this->assertSame($content, $whole->streamedContent());
            $whole->assertHeader('ETag', '"x"');
            $range->assertStatus(206)->assertHeader('Content-Range', 'bytes 100-199/' . strlen($content));
            $this->assertSame(substr($content, 100, 100), $range->streamedContent());
            $this->assertSame($content, $loose->streamedContent());

            // And the other way round: answered while encrypted, decrypted meanwhile.
            $encrypted = $this->createTestResponse(app(ShareDownloads::class)->looseFileResponse(Request::create('/'), $path, 'a.bin', null), Request::create('/'));
            app(StorageEncryption::class)->decryptFile($path);
            $this->assertFalse(StorageEncryption::isEncrypted($path));
            $this->assertSame($content, $encrypted->streamedContent());
        } finally {
            $this->removeTree($root);
        }
    }

    public function test_checksums_are_the_same_whether_the_files_are_encrypted_or_not(): void
    {
        $user = $this->user();
        $share = $this->existingShare($user, ['a.txt' => 'aaa', 'b.txt' => 'bbb']);
        $this->setEnabled(true);
        (new EncryptShareFiles($share->id))->handle(app(StorageEncryption::class));
        $fromEncryption = $share->files()->orderBy('id')->pluck('crc32')->all();

        File::query()->update(['crc32' => null]);
        (new ComputeFileChecksums($share->id))->handle();

        $this->assertSame($fromEncryption, $share->files()->orderBy('id')->pluck('crc32')->all());
    }

    // ── thumbnails ──────────────────────────────────────────────────────────

    public function test_a_share_file_that_cannot_be_decrypted_is_marked_as_failed(): void
    {
        $user = $this->user();
        $png = (string) (new ImageManager(new Driver()))->create(400, 200)->fill('00ff00')->toPng();
        $share = $this->existingShare($user, ['photo.png' => $png]);
        $file = $share->files()->first();
        $file->update(['type' => 'image/png']);
        $path = $this->path($share, 'photo.png');
        app(StorageEncryption::class)->encryptFile($path);
        $bytes = file_get_contents($path);
        $bytes[100] = chr(ord($bytes[100]) ^ 1);
        file_put_contents($path, $bytes);

        $this->assertNull(app(ThumbnailService::class)->shareFileThumbnail($share, $file->fresh()));

        $this->assertFileExists(storage_path('app/shares/thumbs/' . $share->id . '/' . $file->id . '.failed'));
    }

    public function test_thumbnail_of_a_file_not_yet_encrypted_is_encrypted_when_encryption_is_on(): void
    {
        $user = $this->user();
        $png = (string) (new ImageManager(new Driver()))->create(400, 200)->fill('00ff00')->toPng();
        $share = $this->existingShare($user, ['photo.png' => $png]);
        $file = $share->files()->first();
        $file->update(['type' => 'image/png']);
        $this->setEnabled(true);

        $thumb = app(ThumbnailService::class)->shareFileThumbnail($share, $file->fresh());

        $this->assertNotNull($thumb);
        $this->assertTrue(StorageEncryption::isEncrypted($thumb));
        $this->assertFalse(StorageEncryption::isEncrypted($this->path($share, 'photo.png')));
    }
}
