<?php

namespace Tests\Feature;

use App\Jobs\maintainDb;
use App\Models\File;
use App\Models\Setting;
use App\Models\UploadSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File as Fs;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;
use ZipArchive;

/**
 * Uploads must stay inside the size limit: no deferred lengths, no zip
 * bombs in bundles, and no abandoned uploads piling up on disk.
 */
class UploadLimitsTest extends TestCase
{
    use RefreshDatabase;

    private const HOOK_KEY = 'test-hook-key';

    private array $cleanup = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
        config(['services.tusd.hook_secret' => self::HOOK_KEY]);

        // A 1 MB limit keeps the test files small.
        Setting::where('key', 'max_share_size')->update(['value' => '1']);
        Setting::where('key', 'max_share_size_unit')->update(['value' => 'MB']);
        Cache::flush();
    }

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $path) {
            is_dir($path) ? Fs::deleteDirectory($path) : @unlink($path);
        }
        parent::tearDown();
    }

    private function user(): User
    {
        return User::createAccount([
            'name' => 'Uploader',
            'email' => 'up' . uniqid() . '@example.com',
            'password' => 'password',
        ], ['active' => true]);
    }

    private function hook(string $type, array $upload, ?User $user = null)
    {
        $headers = $user ? ['Authorization' => ['Bearer ' . JWTAuth::fromUser($user)]] : [];

        return $this->postJson('/api/tusd-hooks', [
            'Type' => $type,
            'Event' => [
                'Upload' => $upload,
                'HTTPRequest' => ['Header' => $headers],
            ],
        ], ['Hook-Secret' => self::HOOK_KEY]);
    }

    public function test_deferred_length_uploads_are_refused(): void
    {
        $this->hook('pre-create', ['Size' => 0, 'SizeIsDeferred' => true, 'MetaData' => []], $this->user())
            ->assertStatus(400)
            ->assertJsonPath('ok', false);
    }

    public function test_normal_uploads_still_pass_pre_create(): void
    {
        $this->hook('pre-create', ['Size' => 1000, 'SizeIsDeferred' => false, 'MetaData' => []], $this->user())
            ->assertOk();
    }

    /**
     * Write a bundle zip into storage/app/uploads and a session for it, then
     * run post-finish on it.
     */
    private function finishBundle(array $manifestFiles, array $zipEntries): UploadSession
    {
        $user = $this->user();
        $uploadId = bin2hex(random_bytes(16));
        $zipPath = storage_path('app/uploads/' . $uploadId);
        $this->cleanup[] = $zipPath;
        $this->cleanup[] = storage_path('app/' . UploadSession::bundleExtractPath($uploadId));
        @mkdir(dirname($zipPath), 0755, true);

        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('__erugo_manifest__.json', json_encode(['files' => $manifestFiles]));
        foreach ($zipEntries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        $session = UploadSession::create([
            'upload_id' => $uploadId,
            'user_id' => $user->id,
            'filename' => 'bundle.zip',
            'filesize' => filesize($zipPath),
            'filetype' => 'application/zip',
            'total_chunks' => 1,
            'chunks_received' => 0,
            'status' => 'pending',
        ]);

        $this->hook('post-finish', [
            'ID' => $uploadId,
            'Size' => filesize($zipPath),
            'MetaData' => ['filename' => 'bundle.zip', 'isBundle' => 'true'],
        ])->assertOk();

        return $session->fresh();
    }

    public function test_a_bundle_that_unpacks_past_the_limit_is_refused(): void
    {
        // 2 MB of zeros compresses to a few KB, but unpacks past the 1 MB limit.
        $session = $this->finishBundle(
            [['path' => 'big.bin', 'originalName' => 'big.bin', 'size' => 10, 'type' => 'application/octet-stream']],
            ['big.bin' => str_repeat("\0", 2 * 1024 * 1024)]
        );

        $this->assertSame('failed', $session->status);
        $this->assertSame(0, File::count());
        $this->assertFileDoesNotExist(storage_path('app/' . UploadSession::bundleExtractPath($session->upload_id) . '/big.bin'));
    }

    public function test_a_bundle_records_real_sizes_and_skips_files_not_in_the_manifest(): void
    {
        $session = $this->finishBundle(
            [['path' => 'notes.txt', 'originalName' => 'notes.txt', 'size' => 0, 'type' => 'text/plain']],
            ['notes.txt' => 'twelve bytes', 'hidden.bin' => str_repeat('x', 5000)]
        );

        $this->assertSame('complete', $session->status);
        $file = File::sole();
        $this->assertSame(12, (int) $file->size);
        $this->assertFileDoesNotExist(storage_path('app/' . UploadSession::bundleExtractPath($session->upload_id) . '/hidden.bin'));
    }

    public function test_a_bundle_is_unpacked_outside_the_tusd_upload_folder(): void
    {
        // tusd reads any <id>.info file under its upload folder and trusts
        // the file path inside it. A bundle must never be able to put one
        // there, so it is unpacked under storage/app/bundles instead.
        $planted = json_encode([
            'ID' => 'planted',
            'Size' => 1000000,
            'Storage' => ['Type' => 'filestore', 'Path' => base_path('public/index.php')],
        ]);
        $session = $this->finishBundle(
            [
                ['path' => 'notes.txt', 'originalName' => 'notes.txt', 'size' => 12, 'type' => 'text/plain'],
                ['path' => 'planted.info', 'originalName' => 'planted.info', 'size' => strlen($planted), 'type' => 'application/json'],
            ],
            ['notes.txt' => 'twelve bytes', 'planted.info' => $planted]
        );

        $this->assertSame('complete', $session->status);
        $extractPath = UploadSession::bundleExtractPath($session->upload_id);
        $this->assertStringStartsWith('bundles/', $extractPath);
        $this->assertDirectoryDoesNotExist(storage_path('app/uploads/' . $session->upload_id . '_extracted'));
        $this->assertFileExists(storage_path('app/' . $extractPath . '/planted.info'));
        $this->assertSame(
            [$extractPath . '/notes.txt', $extractPath . '/planted.info'],
            File::orderBy('id')->pluck('temp_path')->all()
        );
    }

    public function test_cleanup_deletes_abandoned_uploads_from_disk(): void
    {
        $dir = storage_path('app/uploads');
        @mkdir($dir, 0755, true);
        $old = $dir . '/' . bin2hex(random_bytes(16));
        $oldExtracted = $old . '_extracted';
        $recent = $dir . '/' . bin2hex(random_bytes(16));
        $oldBundle = storage_path('app/' . UploadSession::bundleExtractPath(bin2hex(random_bytes(16))));
        $recentBundle = storage_path('app/' . UploadSession::bundleExtractPath(bin2hex(random_bytes(16))));
        $this->cleanup = array_merge($this->cleanup, [$old, $old . '.info', $oldExtracted, $recent, $oldBundle, $recentBundle]);

        file_put_contents($old, 'abandoned');
        file_put_contents($old . '.info', '{}');
        mkdir($oldExtracted);
        file_put_contents($oldExtracted . '/f.txt', 'x');
        file_put_contents($recent, 'still uploading');
        mkdir($oldBundle, 0755, true);
        file_put_contents($oldBundle . '/f.txt', 'x');
        mkdir($recentBundle, 0755, true);

        $eightDaysAgo = now()->subDays(8)->getTimestamp();
        touch($old, $eightDaysAgo);
        touch($old . '.info', $eightDaysAgo);
        touch($oldExtracted, $eightDaysAgo);
        touch($oldBundle, $eightDaysAgo);

        (new maintainDb())->handle();

        $this->assertFileDoesNotExist($old);
        $this->assertFileDoesNotExist($old . '.info');
        $this->assertDirectoryDoesNotExist($oldExtracted);
        $this->assertFileExists($recent);
        $this->assertDirectoryDoesNotExist($oldBundle);
        $this->assertDirectoryExists($recentBundle);
    }
}
