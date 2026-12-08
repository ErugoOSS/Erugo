<?php

namespace Tests\Feature;

use App\Jobs\ComputeFileChecksums;
use App\Models\File;
use App\Models\Share;
use App\Models\User;
use App\Services\ShareDownloads;
use App\Services\StorageEncryption;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Intervention\Image\Drivers\Imagick\Driver;
use Intervention\Image\ImageManager;
use Tests\TestCase;

/**
 * Files encrypted at rest and plain files live side by side: every way of
 * reading a share's files gives their content, whichever kind they are.
 */
class EncryptedShareReadTest extends TestCase
{
    use RefreshDatabase;

    private array $createdDirs = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['app.storage_encryption_key' => base64_encode(str_repeat("B", 32))]);
    }

    protected function tearDown(): void
    {
        foreach ($this->createdDirs as $dir) {
            $this->removeTree($dir);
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

    /**
     * A share with real files on disk. $files maps relative path => content;
     * the ones named in $encrypted are encrypted at rest.
     */
    private function makeShare(array $files, array $encrypted = [], array $attrs = [], string $type = 'text/plain'): Share
    {
        $owner = User::createAccount([
            'name' => 'Owner',
            'email' => 'owner' . Str::random(6) . '@example.com',
            'password' => 'password',
        ], ['active' => true]);
        $longId = 'share-' . Str::random(8);
        $path = $owner->id . '/' . $longId;
        $dir = storage_path('app/shares/' . $path);
        $this->createdDirs[] = $dir;

        $share = Share::create($attrs + [
            'user_id' => $owner->id,
            'name' => 'Holiday photos',
            'path' => $path,
            'long_id' => $longId,
            'size' => array_sum(array_map('strlen', $files)),
            'file_count' => count($files),
            'expires_at' => Carbon::now()->addDays(7),
            'status' => 'ready',
        ]);
        $this->createdDirs[] = storage_path('app/shares/thumbs/' . $share->id);

        foreach ($files as $relative => $content) {
            $full = $dir . '/' . $relative;
            if (!is_dir(dirname($full))) {
                mkdir(dirname($full), 0755, true);
            }
            file_put_contents($full, $content);
            if (in_array($relative, $encrypted, true)) {
                app(StorageEncryption::class)->encryptFile($full);
            }
            $folder = trim(dirname($relative), '.');
            File::create([
                'name' => basename($relative),
                'original_name' => basename($relative),
                'size' => strlen($content),
                'type' => $type,
                'share_id' => $share->id,
                'full_path' => $folder !== '' ? $folder : null,
                'storage_id' => (string) Str::uuid(),
            ]);
        }

        return $share->fresh(['files']);
    }

    private function unzip(string $bytes): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'erugo-zip-test');
        file_put_contents($tmp, $bytes);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($tmp, \ZipArchive::CHECKCONS) === true, 'zip should open and be consistent');
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entries[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }
        $zip->close();
        unlink($tmp);
        ksort($entries);

        return $entries;
    }

    private function fileId(Share $share, string $name): int
    {
        return $share->files->firstWhere('name', $name)->id;
    }

    // ── one file ────────────────────────────────────────────────────────────

    public function test_an_encrypted_file_downloads_as_its_content(): void
    {
        $content = random_bytes(StorageEncryption::CHUNK_SIZE + 5000);
        $share = $this->makeShare(['only.bin' => $content], ['only.bin']);
        $this->assertTrue(StorageEncryption::isEncrypted($share->folderPath() . '/only.bin'));

        $response = $this->get("/api/shares/{$share->long_id}/download");

        $response->assertOk();
        $this->assertSame((string) strlen($content), (string) $response->headers->get('Content-Length'));
        $this->assertSame('bytes', $response->headers->get('Accept-Ranges'));
        $this->assertStringContainsString('only.bin', $response->headers->get('Content-Disposition'));
        $this->assertSame($content, $response->streamedContent());
        $this->assertSame(1, $share->fresh()->download_count);
    }

    public function test_an_encrypted_file_resumes_across_chunks_without_counting_again(): void
    {
        $content = random_bytes(2 * StorageEncryption::CHUNK_SIZE + 10);
        $share = $this->makeShare(['only.bin' => $content], ['only.bin'], ['download_limit' => 1]);

        $first = $this->get("/api/shares/{$share->long_id}/download");
        $etag = $first->headers->get('ETag');
        $this->assertSame($content, $first->streamedContent());

        $from = StorageEncryption::CHUNK_SIZE - 7;
        $rest = $this->get("/api/shares/{$share->long_id}/download", ['Range' => "bytes={$from}-", 'If-Range' => $etag]);
        $rest->assertStatus(206);
        $rest->assertHeader('Content-Range', "bytes {$from}-" . (strlen($content) - 1) . '/' . strlen($content));
        $this->assertSame(substr($content, $from), $rest->streamedContent());
        $this->assertSame(1, $share->fresh()->download_count);

        // Past the end.
        $this->get("/api/shares/{$share->long_id}/download", ['Range' => 'bytes=' . strlen($content) . '-', 'If-Range' => $etag])
            ->assertStatus(416);
    }

    public function test_a_range_for_another_download_gets_the_whole_file(): void
    {
        $share = $this->makeShare(['only.txt' => str_repeat('x', 9000)], ['only.txt']);

        $response = $this->get("/api/shares/{$share->long_id}/download", ['Range' => 'bytes=8000-', 'If-Range' => '"made-up"']);

        $response->assertOk();
        $this->assertSame(str_repeat('x', 9000), $response->streamedContent());
    }

    public function test_a_plain_file_still_downloads_as_before(): void
    {
        $share = $this->makeShare(['only.txt' => 'plain']);

        $response = $this->get("/api/shares/{$share->long_id}/download");

        $response->assertOk();
        $this->assertSame('plain', $response->streamedContent());
    }

    public function test_one_file_of_a_share_by_path(): void
    {
        $share = $this->makeShare(['a.txt' => 'aaa', 'sub/b.txt' => 'bbb'], ['sub/b.txt']);

        $this->assertSame('bbb', $this->get("/api/shares/{$share->long_id}/download/file/sub/b.txt")->streamedContent());
        $this->assertSame('aaa', $this->get("/api/shares/{$share->long_id}/download/file/a.txt")->streamedContent());
    }

    public function test_without_the_key_an_encrypted_file_is_not_sent(): void
    {
        $this->withoutVite();
        $share = $this->makeShare(['a.txt' => 'aaa', 'b.txt' => 'bbb'], ['b.txt']);
        config(['app.storage_encryption_key' => '']);

        $this->getJson("/api/app/v1/shares/{$share->long_id}/download")
            ->assertStatus(404)
            ->assertJsonPath('code', 'SHARE_FILE_NOT_FOUND');
        $this->get("/api/shares/{$share->long_id}/download/file/b.txt")->assertNotFound();
        $this->assertSame(0, $share->fresh()->download_count);

        // The plain one still downloads.
        $this->assertSame('aaa', $this->get("/api/shares/{$share->long_id}/download/file/a.txt")->streamedContent());
    }

    // ── a zip of several files ──────────────────────────────────────────────

    public function test_a_zip_mixes_encrypted_and_plain_files(): void
    {
        $big = random_bytes(StorageEncryption::CHUNK_SIZE + 333);
        $share = $this->makeShare(['a.txt' => 'aaa', 'sub/big.bin' => $big, 'c.txt' => ''], ['sub/big.bin', 'c.txt']);

        $response = $this->get("/api/shares/{$share->long_id}/download");

        $response->assertOk();
        $body = $response->streamedContent();
        $this->assertSame((int) $response->headers->get('Content-Length'), strlen($body));
        $this->assertSame(['a.txt' => 'aaa', 'c.txt' => '', 'sub/big.bin' => $big], $this->unzip($body));

        // The CRC32s worked out on the way are those of the content.
        $this->assertSame(crc32($big), (int) $share->files()->where('name', 'big.bin')->value('crc32'));
    }

    public function test_checksums_are_of_the_content_and_the_zip_resumes(): void
    {
        $big = random_bytes(StorageEncryption::CHUNK_SIZE + 333);
        $share = $this->makeShare(['a.txt' => str_repeat('a', 5000), 'big.bin' => $big], ['big.bin']);

        (new ComputeFileChecksums($share->id))->handle();
        $this->assertSame([crc32(str_repeat('a', 5000)), crc32($big)], $share->files()->orderBy('id')->pluck('crc32')->map(fn ($c) => (int) $c)->all());

        $first = $this->get("/api/shares/{$share->long_id}/download");
        $this->assertSame('bytes', $first->headers->get('Accept-Ranges'));
        $whole = $first->streamedContent();
        $etag = $first->headers->get('ETag');

        // Starting inside the encrypted file, past its first chunk.
        foreach ([5100, 5200 + StorageEncryption::CHUNK_SIZE, strlen($whole) - 10] as $from) {
            $part = $this->get("/api/shares/{$share->long_id}/download", ['Range' => "bytes={$from}-", 'If-Range' => $etag]);
            $part->assertStatus(206);
            $this->assertSame(substr($whole, $from), $part->streamedContent(), "from $from");
        }
        $this->assertSame(1, $share->fresh()->download_count);
    }

    public function test_checksum_job_skips_encrypted_files_without_the_key(): void
    {
        $share = $this->makeShare(['a.txt' => 'aaa', 'b.txt' => 'bbb'], ['b.txt']);
        config(['app.storage_encryption_key' => '']);

        (new ComputeFileChecksums($share->id))->handle();

        $this->assertSame(crc32('aaa'), (int) $share->files()->where('name', 'a.txt')->value('crc32'));
        $this->assertNull($share->files()->where('name', 'b.txt')->value('crc32'));
    }

    public function test_a_selection_of_encrypted_files_downloads_as_a_zip(): void
    {
        $share = $this->makeShare(['a.txt' => 'aaa', 'b.txt' => 'bbb', 'sub/c.txt' => 'ccc'], ['a.txt', 'sub/c.txt']);
        $ids = $this->fileId($share, 'a.txt') . ',' . $this->fileId($share, 'c.txt');

        $response = $this->get("/api/app/v1/shares/{$share->long_id}/download?files={$ids}");

        $response->assertOk();
        $this->assertSame(['a.txt' => 'aaa', 'sub/c.txt' => 'ccc'], $this->unzip($response->streamedContent()));
    }

    public function test_loose_zip_reads_encrypted_files(): void
    {
        $share = $this->makeShare(['a.txt' => 'aaa', 'b.txt' => 'bbb'], ['b.txt']);
        $folder = $share->folderPath();

        $response = app(ShareDownloads::class)->looseZipResponse(Request::create('/'), [
            ['path' => $folder . '/a.txt', 'name' => 'a.txt'],
            ['path' => $folder . '/b.txt', 'name' => 'b.txt'],
        ], 'files.zip');

        ob_start();
        $response->sendContent();
        $body = ob_get_clean();

        $this->assertSame((int) $response->headers->get('Content-Length'), strlen($body));
        $this->assertSame(['a.txt' => 'aaa', 'b.txt' => 'bbb'], $this->unzip($body));
    }

    // ── thumbnails ──────────────────────────────────────────────────────────

    private function png(int $width = 1600, int $height = 800): string
    {
        return (string) (new ImageManager(new Driver()))->create($width, $height)->fill('ff0000')->toPng();
    }

    private function thumbWorkDirs(): array
    {
        return glob(sys_get_temp_dir() . '/erugo_thumb_*') ?: [];
    }

    public function test_thumbnail_of_an_encrypted_file_is_encrypted_and_served_decrypted(): void
    {
        $this->seed();
        Queue::fake();
        $share = $this->makeShare(['photo.png' => $this->png()], ['photo.png'], type: 'image/png');
        $file = $share->files->first();
        $before = $this->thumbWorkDirs();

        $response = $this->get("/api/shares/{$share->long_id}/files/{$file->id}/thumb?size=medium")
            ->assertOk()
            ->assertHeader('Content-Type', 'image/webp');

        $this->assertSame(600, (new ImageManager(new Driver()))->read($response->getContent())->width());
        $cached = storage_path('app/shares/thumbs/' . $share->id . '/' . $file->id . '_medium.webp');
        $this->assertTrue(StorageEncryption::isEncrypted($cached));
        $this->assertSame($before, $this->thumbWorkDirs(), 'the decrypted copy is removed');
        $this->assertSame([$file->id . '_medium.webp'], array_values(array_diff(scandir(dirname($cached)), ['.', '..'])));

        // From the cache the second time.
        $again = $this->get("/api/shares/{$share->long_id}/files/{$file->id}/thumb?size=medium")->assertOk();
        $this->assertSame($response->getContent(), $again->getContent());

        // Without the key, nothing, and it isn't marked as failed.
        config(['app.storage_encryption_key' => '']);
        $this->get("/api/shares/{$share->long_id}/files/{$file->id}/thumb?size=medium")->assertNotFound();
        $this->get("/api/shares/{$share->long_id}/files/{$file->id}/thumb")->assertNotFound();
        $this->assertFileDoesNotExist(dirname($cached) . '/' . $file->id . '.failed');
    }

    public function test_thumbnail_of_a_plain_file_stays_plain(): void
    {
        $this->seed();
        Queue::fake();
        $share = $this->makeShare(['photo.png' => $this->png()], type: 'image/png');
        $file = $share->files->first();

        $this->get("/api/shares/{$share->long_id}/files/{$file->id}/thumb")->assertOk();

        $this->assertFalse(StorageEncryption::isEncrypted(storage_path('app/shares/thumbs/' . $share->id . '/' . $file->id . '.webp')));
    }

    // ── content from a user that looks encrypted ────────────────────────────

    private function setEnabled(bool $on): void
    {
        \App\Models\Setting::where('key', StorageEncryption::SETTING_ENABLED)->update(['value' => $on ? 'true' : 'false']);
        app(\App\Services\SettingsService::class)->clearCache();
    }

    /** An Erugo ciphertext of $secret, as someone who copied it off the disk has it. */
    private function stolenCiphertext(string $secret): string
    {
        $path = tempnam(sys_get_temp_dir(), 'erugo-stolen');
        file_put_contents($path, $secret);
        app(StorageEncryption::class)->encryptFile($path);
        $bytes = file_get_contents($path);
        unlink($path);

        return $bytes;
    }

    public function test_an_uploaded_ciphertext_is_wrapped_and_sent_back_as_uploaded(): void
    {
        $this->setEnabled(false);
        $stolen = $this->stolenCiphertext('the secret');
        $share = $this->makeShare(['upload.bin' => $stolen]);
        $path = $share->folderPath() . '/upload.bin';

        app(StorageEncryption::class)->protectUserFile($path);

        $this->assertSame(strlen($stolen), StorageEncryption::plainSize($path));
        $response = $this->get("/api/shares/{$share->long_id}/download");
        $this->assertSame($stolen, $response->streamedContent());

        // Turning encryption off leaves it wrapped.
        $this->assertFalse(app(StorageEncryption::class)->decryptFile($path));
        $this->assertSame($stolen, $this->get("/api/shares/{$share->long_id}/download")->streamedContent());
    }

    public function test_an_uploaded_ciphertext_without_a_key_is_refused(): void
    {
        $stolen = $this->stolenCiphertext('the secret');
        $share = $this->makeShare(['upload.bin' => $stolen, 'plain.txt' => 'plain']);
        config(['app.storage_encryption_key' => '']);

        try {
            app(StorageEncryption::class)->protectUserFile($share->folderPath() . '/upload.bin');
            $this->fail('A file that looks encrypted must be refused without a key');
        } catch (\RuntimeException) {
        }

        // Other content is stored as it is.
        app(StorageEncryption::class)->protectUserFile($share->folderPath() . '/plain.txt');
        $this->assertStringEqualsFile($share->folderPath() . '/plain.txt', 'plain');
    }

    public function test_other_uploaded_content_is_encrypted_only_when_encryption_is_on(): void
    {
        $share = $this->makeShare(['a.txt' => 'aaa', 'b.txt' => 'bbb']);

        $this->setEnabled(false);
        app(StorageEncryption::class)->protectUserFile($share->folderPath() . '/a.txt');
        $this->assertStringEqualsFile($share->folderPath() . '/a.txt', 'aaa');

        $this->setEnabled(true);
        app(StorageEncryption::class)->protectUserFile($share->folderPath() . '/b.txt');
        $this->assertTrue(StorageEncryption::isEncrypted($share->folderPath() . '/b.txt'));
        $this->assertSame('bbb', $this->get("/api/shares/{$share->long_id}/download/file/b.txt")->streamedContent());

        // A file of ours decrypts as before.
        $this->assertTrue(app(StorageEncryption::class)->decryptFile($share->folderPath() . '/b.txt'));
        $this->assertStringEqualsFile($share->folderPath() . '/b.txt', 'bbb');
    }
}
