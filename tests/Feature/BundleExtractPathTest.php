<?php

namespace Tests\Feature;

use App\Models\File;
use App\Models\UploadSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File as Fs;
use Tests\TestCase;
use ZipArchive;

/**
 * tusd reads any <id>.info file under its upload folder and trusts the file
 * path inside it. A bundle must never be able to put one there, so bundles
 * are unpacked under storage/app/bundles instead.
 */
class BundleExtractPathTest extends TestCase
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
    }

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $path) {
            is_dir($path) ? Fs::deleteDirectory($path) : @unlink($path);
        }
        parent::tearDown();
    }

    public function test_a_bundle_is_unpacked_outside_the_tusd_upload_folder(): void
    {
        $user = User::createAccount([
            'name' => 'Uploader',
            'email' => 'up' . uniqid() . '@example.com',
            'password' => 'password',
        ], ['active' => true]);

        $uploadId = bin2hex(random_bytes(16));
        $zipPath = storage_path('app/uploads/' . $uploadId);
        $extractPath = UploadSession::bundleExtractPath($uploadId);
        $this->cleanup = [$zipPath, $zipPath . '_extracted', storage_path('app/' . $extractPath)];
        @mkdir(dirname($zipPath), 0755, true);

        $planted = json_encode([
            'ID' => 'planted',
            'Size' => 1000000,
            'Storage' => ['Type' => 'filestore', 'Path' => base_path('public/index.php')],
        ]);
        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('__erugo_manifest__.json', json_encode(['files' => [
            ['path' => 'notes.txt', 'originalName' => 'notes.txt', 'size' => 12, 'type' => 'text/plain'],
            ['path' => 'planted.info', 'originalName' => 'planted.info', 'size' => strlen($planted), 'type' => 'application/json'],
        ]]));
        $zip->addFromString('notes.txt', 'twelve bytes');
        $zip->addFromString('planted.info', $planted);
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
                'Upload' => [
                    'ID' => $uploadId,
                    'Size' => filesize($zipPath),
                    'MetaData' => ['filename' => 'bundle.zip', 'isBundle' => 'true'],
                ],
                'HTTPRequest' => ['Header' => []],
            ],
        ], ['Hook-Secret' => self::HOOK_KEY])->assertOk();

        $this->assertSame('complete', UploadSession::where('upload_id', $uploadId)->value('status'));
        $this->assertStringStartsWith('bundles/', $extractPath);
        $this->assertDirectoryDoesNotExist(storage_path('app/uploads/' . $uploadId . '_extracted'));
        $this->assertFileExists(storage_path('app/' . $extractPath . '/planted.info'));
        $this->assertSame(
            [$extractPath . '/notes.txt', $extractPath . '/planted.info'],
            File::orderBy('id')->pluck('temp_path')->all()
        );
    }
}
