<?php

namespace Tests\Feature;

use App\Jobs\ConvertZippedShares;
use App\Models\File;
use App\Models\Share;
use App\Models\User;
use App\Services\StorageEncryption;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Intervention\Image\Drivers\Imagick\Driver;
use Intervention\Image\ImageManager;
use Tests\TestCase;

/**
 * erugo-security kept a multi-file share as one zip, encrypted at rest.
 * Those shares download, give thumbnails and unpack like the plain zips of
 * older versions, and their files are never left plain on disk.
 */
class EncryptedLegacyZipTest extends TestCase
{
    use RefreshDatabase;

    private array $createdDirs = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['app.storage_encryption_key' => base64_encode(str_repeat("\x42", 32))]);
    }

    protected function tearDown(): void
    {
        foreach ($this->createdDirs as $dir) {
            $this->removeTree($dir);
            if (is_file($dir . '.zip')) {
                unlink($dir . '.zip');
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

    /**
     * A share whose files are only in a zip beside where its folder would
     * be, written by ZipArchive (deflated, entries named full_path/name) and
     * then encrypted unless $encrypt is false. Entries named in $stored are
     * kept uncompressed. $patch can change the zip's bytes before that.
     */
    private function makeZippedShare(array $files, array $stored = [], bool $encrypt = true, ?\Closure $patch = null, string $type = 'text/plain'): Share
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

        @mkdir(dirname($dir), 0755, true);
        $zip = new \ZipArchive();
        $zip->open($dir . '.zip', \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($files as $relative => $content) {
            $zip->addFromString($relative, $content);
            if (in_array($relative, $stored, true)) {
                $zip->setCompressionName($relative, \ZipArchive::CM_STORE);
            }
        }
        $zip->close();
        if ($patch) {
            file_put_contents($dir . '.zip', $patch(file_get_contents($dir . '.zip')));
        }
        if ($encrypt) {
            app(StorageEncryption::class)->encryptFile($dir . '.zip');
        }

        $share = Share::create([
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

    /** Every file under $dir, relative to it. */
    private function filesIn(string $dir): array
    {
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $info) {
            $found[] = substr($info->getPathname(), strlen($dir) + 1);
        }
        sort($found);

        return $found;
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

    // ── downloading ─────────────────────────────────────────────────────────

    public function test_whole_share_is_the_decrypted_zip_and_resumes(): void
    {
        $files = ['a.txt' => 'aaa', 'sub/b.txt' => str_repeat('b', 50000)];
        $share = $this->makeZippedShare($files);

        $first = $this->get("/api/shares/{$share->long_id}/download");
        $first->assertOk();
        $first->assertHeader('Content-Type', 'application/zip');
        $whole = $first->streamedContent();
        ksort($files);
        $this->assertSame($files, $this->unzip($whole));

        $rest = $this->get("/api/shares/{$share->long_id}/download", ['Range' => 'bytes=100-', 'If-Range' => $first->headers->get('ETag')]);
        $rest->assertStatus(206);
        $this->assertSame(substr($whole, 100), $rest->streamedContent());
        $this->assertSame(1, $share->fresh()->download_count);
    }

    public function test_one_file_comes_out_of_the_encrypted_zip(): void
    {
        $big = random_bytes(300000);
        $share = $this->makeZippedShare(['a.txt' => 'aaa', 'sub/big.bin' => $big, 'c.txt' => 'ccc']);

        $response = $this->get("/api/shares/{$share->long_id}/download/file/sub/big.bin");

        $response->assertOk();
        $this->assertSame((string) strlen($big), (string) $response->headers->get('Content-Length'));
        $this->assertSame($big, $response->streamedContent());
        $this->assertSame('ccc', $this->get("/api/shares/{$share->long_id}/download?files=" . $this->fileId($share, 'c.txt'))->streamedContent());
    }

    public function test_a_selection_from_the_encrypted_zip_is_a_resumable_zip(): void
    {
        $big = random_bytes(300000);
        $text = str_repeat('compressible ', 40000);
        $share = $this->makeZippedShare(
            ['a.txt' => 'aaa', 'sub/big.bin' => $big, 'text.txt' => $text, 'stored.txt' => 'kept as is', 'z.txt' => 'last'],
            stored: ['stored.txt']
        );
        $ids = implode(',', [$this->fileId($share, 'big.bin'), $this->fileId($share, 'text.txt'), $this->fileId($share, 'stored.txt')]);

        $first = $this->get("/api/shares/{$share->long_id}/download?files={$ids}");
        $first->assertOk();
        $this->assertSame('bytes', $first->headers->get('Accept-Ranges'));
        $whole = $first->streamedContent();
        $this->assertSame((int) $first->headers->get('Content-Length'), strlen($whole));
        $this->assertSame(['stored.txt' => 'kept as is', 'sub/big.bin' => $big, 'text.txt' => $text], $this->unzip($whole));

        foreach ([1000, 150000, 400000, strlen($whole) - 5] as $from) {
            $part = $this->get("/api/shares/{$share->long_id}/download?files={$ids}", ['Range' => "bytes={$from}-", 'If-Range' => $first->headers->get('ETag')]);
            $part->assertStatus(206);
            $this->assertSame(substr($whole, $from), $part->streamedContent(), "from $from");
        }
        $this->assertFileDoesNotExist($share->folderPath());
    }

    public function test_without_the_key_nothing_comes_out_of_an_encrypted_zip(): void
    {
        $share = $this->makeZippedShare(['a.txt' => 'aaa', 'b.txt' => 'bbb']);
        config(['app.storage_encryption_key' => '']);

        $this->getJson("/api/app/v1/shares/{$share->long_id}/download")->assertStatus(404);
        $this->getJson("/api/app/v1/shares/{$share->long_id}/download?files=" . $this->fileId($share, 'a.txt'))->assertStatus(404);
        $this->assertSame(0, $share->fresh()->download_count);
    }

    // ── unpacking ───────────────────────────────────────────────────────────

    public function test_unpacking_encrypts_every_file_and_keeps_its_checksum(): void
    {
        $big = random_bytes(StorageEncryption::CHUNK_SIZE + 4000);
        $share = $this->makeZippedShare(['a.txt' => 'aaa', 'sub/big.bin' => $big, 'empty.txt' => ''], stored: ['a.txt']);

        $this->assertTrue($share->unpackZip());

        $folder = $share->folderPath();
        $this->assertSame(['a.txt', 'empty.txt', 'sub/big.bin'], $this->filesIn($folder));
        foreach (['a.txt', 'empty.txt', 'sub/big.bin'] as $name) {
            $this->assertTrue(StorageEncryption::isEncrypted($folder . '/' . $name), $name);
        }
        $this->assertFileDoesNotExist($folder . '.zip');
        $this->assertSame([crc32('aaa'), crc32($big), crc32('')], $share->files()->orderBy('id')->pluck('crc32')->map(fn ($c) => (int) $c)->all());

        $response = $this->get("/api/shares/{$share->long_id}/download");
        $this->assertSame('bytes', $response->headers->get('Accept-Ranges'));
        $this->assertSame(['a.txt' => 'aaa', 'empty.txt' => '', 'sub/big.bin' => $big], $this->unzip($response->streamedContent()));
    }

    public function test_an_entry_that_looks_encrypted_comes_back_as_it_was(): void
    {
        $stolen = $this->stolenCiphertext('the secret');
        $share = $this->makeZippedShare(['a.txt' => 'aaa', 'stolen.bin' => $stolen]);

        $this->assertTrue($share->unpackZip());

        $this->assertSame($stolen, $this->get("/api/shares/{$share->long_id}/download/file/stolen.bin")->streamedContent());
    }

    public function test_a_plain_zip_entry_that_looks_encrypted_is_wrapped(): void
    {
        $stolen = $this->stolenCiphertext('the secret');
        $share = $this->makeZippedShare(['a.txt' => 'aaa', 'stolen.bin' => $stolen], encrypt: false);

        $this->assertTrue($share->unpackZip());

        $this->assertStringEqualsFile($share->folderPath() . '/a.txt', 'aaa');
        $this->assertSame($stolen, $this->get("/api/shares/{$share->long_id}/download/file/stolen.bin")->streamedContent());
    }

    public function test_a_plain_zip_entry_that_looks_encrypted_is_refused_without_a_key(): void
    {
        $stolen = $this->stolenCiphertext('the secret');
        $share = $this->makeZippedShare(['a.txt' => 'aaa', 'stolen.bin' => $stolen], encrypt: false);
        config(['app.storage_encryption_key' => '']);

        $this->assertFalse($share->unpackZip());

        $this->assertFileExists($share->folderPath() . '.zip');
        $this->assertFileDoesNotExist($share->folderPath() . '/stolen.bin');
        $this->assertSame([], array_filter($this->filesIn($share->folderPath()), fn ($f) => str_contains($f, '.part-')));
    }

    public function test_a_wrong_checksum_leaves_the_zip_and_no_file(): void
    {
        // Change the CRC32 that the central directory gives for b.txt.
        $patch = function (string $zip): string {
            $at = strpos($zip, "PK\x01\x02");
            while ($at !== false) {
                $nameLength = unpack('v', substr($zip, $at + 28, 2))[1];
                if (substr($zip, $at + 46, $nameLength) === 'b.txt') {
                    return substr_replace($zip, pack('V', crc32('something else')), $at + 16, 4);
                }
                $at = strpos($zip, "PK\x01\x02", $at + 4);
            }
            $this->fail('entry not found');
        };
        $share = $this->makeZippedShare(['a.txt' => 'aaa', 'b.txt' => 'bbb'], patch: $patch);

        $this->assertFalse($share->unpackZip());

        $this->assertFileExists($share->folderPath() . '.zip');
        $this->assertSame(['a.txt'], $this->filesIn($share->folderPath()));
        $this->assertTrue(StorageEncryption::isEncrypted($share->folderPath() . '/a.txt'));
    }

    public function test_without_the_key_the_conversion_job_leaves_encrypted_zips_alone(): void
    {
        $share = $this->makeZippedShare(['a.txt' => 'aaa', 'b.txt' => 'bbb']);
        $zipBytes = file_get_contents($share->folderPath() . '.zip');
        config(['app.storage_encryption_key' => '']);

        (new ConvertZippedShares())->handle();

        $this->assertStringEqualsFile($share->folderPath() . '.zip', $zipBytes);
        $this->assertDirectoryDoesNotExist($share->folderPath());
        $this->assertTrue(Cache::has('convert-zipped-share-failed:' . $share->id));
    }

    public function test_conversion_job_unpacks_encrypted_zips(): void
    {
        $share = $this->makeZippedShare(['a.txt' => 'aaa', 'b.txt' => 'bbb']);

        (new ConvertZippedShares())->handle();

        $this->assertFileDoesNotExist($share->folderPath() . '.zip');
        $this->assertTrue(StorageEncryption::isEncrypted($share->folderPath() . '/b.txt'));
        $this->assertSame('bbb', $this->get("/api/shares/{$share->long_id}/download/file/b.txt")->streamedContent());
    }

    // ── thumbnails ──────────────────────────────────────────────────────────

    public function test_thumbnail_comes_out_of_the_encrypted_zip_when_the_folder_has_slashes_around_it(): void
    {
        $this->seed();
        Queue::fake();
        $png = (string) (new ImageManager(new Driver()))->create(400, 200)->fill('ff0000')->toPng();
        $share = $this->makeZippedShare(['folder/photo.png' => $png, 'other.txt' => 'x'], type: 'image/png');
        $file = $share->files->firstWhere('name', 'photo.png');
        $file->update(['full_path' => '/folder/']);

        $this->get("/api/shares/{$share->long_id}/files/{$file->id}/thumb")->assertOk();
    }

    public function test_thumbnail_comes_out_of_the_encrypted_zip_encrypted(): void
    {
        $this->seed();
        Queue::fake();
        $png = (string) (new ImageManager(new Driver()))->create(1600, 800)->fill('ff0000')->toPng();
        $share = $this->makeZippedShare(['photo.png' => $png, 'other.png' => $png], type: 'image/png');
        $file = $share->files->firstWhere('name', 'photo.png');
        $before = glob(sys_get_temp_dir() . '/erugo_thumb_*') ?: [];

        $response = $this->get("/api/shares/{$share->long_id}/files/{$file->id}/thumb")->assertOk();

        $this->assertSame(200, (new ImageManager(new Driver()))->read($response->getContent())->width());
        $this->assertTrue(StorageEncryption::isEncrypted(storage_path('app/shares/thumbs/' . $share->id . '/' . $file->id . '.webp')));
        $this->assertSame($before, glob(sys_get_temp_dir() . '/erugo_thumb_*') ?: []);
    }
}
