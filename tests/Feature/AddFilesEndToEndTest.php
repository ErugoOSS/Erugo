<?php

namespace Tests\Feature;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Models\User;
use App\Models\Share;
use App\Models\File;
use App\Models\Setting;
use App\Models\UploadSession;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

/**
 * End-to-end test suite for the add-files-to-share feature.
 *
 * Shares are not zipped on disk. Added files stay loose in the share folder,
 * a single file downloads as itself, and "download all" is a zip written as
 * it is sent. The tests read that zip back out of the response.
 *
 * A share made before that change may still be packed in a zip; adding files
 * to one unpacks it first. makeShareWithDiskFiles() builds multi-file shares
 * that way round (folder and zip both present) to cover it.
 */
class AddFilesEndToEndTest extends TestCase
{
    use RefreshDatabase;

    // ──────────────────────────────────────────────────────────────────────────
    // Setup / teardown
    // ──────────────────────────────────────────────────────────────────────────

    protected function setUp(): void
    {
        parent::setUp();

        // Suppress share-deleted emails (sendEmail uses a live SMTP mailer).
        Setting::updateOrCreate(
            ['key' => 'emails_share_deleted_enabled'],
            ['value' => '0', 'group' => 'emails']
        );

        // Seed the UI settings required by shares/failed.blade.php (getSettings() reads group LIKE 'ui%').
        $uiDefaults = [
            'application_name'    => 'Erugo Test',
            'css_primary_color'   => '#000000',
            'css_secondary_color' => '#000000',
            'css_accent_color'    => '#000000',
            'css_accent_color_light' => '#000000',
        ];
        foreach ($uiDefaults as $key => $value) {
            Setting::updateOrCreate(['key' => $key], ['value' => $value, 'group' => 'ui']);
        }
    }

    protected function tearDown(): void
    {
        $sharesRoot = storage_path('app/shares');
        if (is_dir($sharesRoot)) {
            $this->recursiveDelete($sharesRoot);
        }
        parent::tearDown();
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Helpers
    // ──────────────────────────────────────────────────────────────────────────

    private function makeUser(bool $admin = false): User
    {
        return User::factory()->create(['admin' => $admin]);
    }

    /**
     * Create a share with real DB records AND real files on disk.
     *
     * @param array $files   [['name' => 'a.txt', 'content' => 'hello'], …]
     */
    private function makeShareWithDiskFiles(User $owner, array $files, array $attrs = []): Share
    {
        $longId = 'share-' . Str::random(8);
        $path   = $owner->id . '/' . $longId;

        $totalSize = array_sum(array_map(fn($f) => strlen($f['content'] ?? ''), $files));

        $share = Share::create(array_merge([
            'user_id'        => $owner->id,
            'name'           => 'Test Share',
            'description'    => '',
            'path'           => $path,
            'long_id'        => $longId,
            'size'           => $totalSize,
            'file_count'     => count($files),
            'download_limit' => null,
            'download_count' => 0,
            'require_email'  => false,
            'expires_at'     => Carbon::now()->addDays(30),
            'status'         => 'ready',
            'public'         => true,
        ], $attrs));

        $shareDir = storage_path('app/shares/' . $path);
        if (!is_dir($shareDir)) {
            mkdir($shareDir, 0755, true);
        }

        foreach ($files as $spec) {
            $name    = $spec['name'];
            $content = $spec['content'] ?? 'test content';
            file_put_contents($shareDir . '/' . $name, $content);
            File::create([
                'name'      => $name,
                'size'      => strlen($content),
                'type'      => 'text/plain',
                'share_id'  => $share->id,
                'temp_path' => null,
                'full_path' => null,
            ]);
        }

        // Multi-file shares start with the zip an older version left behind.
        if (count($files) > 1) {
            $zipPath = storage_path('app/shares/' . $owner->id . '/' . $longId . '.zip');
            $this->buildZip($shareDir, $zipPath);
        }

        return $share;
    }

    /**
     * Create a completed upload session with a real temp file on disk.
     * Returns the uploadId to pass to POST /api/shares/{id}/add-files.
     */
    private function makeUploadSession(
        User   $user,
        string $filename = 'new.txt',
        string $content  = 'uploaded content'
    ): string {
        $uploadId = Str::random(16);
        $tempPath = 'uploads/' . $uploadId;
        $destDir  = storage_path('app/uploads');
        if (!is_dir($destDir)) {
            mkdir($destDir, 0755, true);
        }
        file_put_contents(storage_path('app/' . $tempPath), $content);

        $file = File::create([
            'name'      => $filename,
            'size'      => strlen($content),
            'type'      => 'text/plain',
            'share_id'  => null,
            'temp_path' => $tempPath,
            'full_path' => null,
        ]);

        UploadSession::create([
            'upload_id'       => $uploadId,
            'user_id'         => $user->id,
            'filename'        => $filename,
            'filesize'        => strlen($content),
            'filetype'        => 'text/plain',
            'total_chunks'    => 1,
            'chunks_received' => 1,
            'status'          => 'complete',
            'file_id'         => $file->id,
        ]);

        return $uploadId;
    }

    /** Build a real zip from all files in $sourceDir into $zipPath. */
    private function buildZip(string $sourceDir, string $zipPath): void
    {
        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $sourceDir = rtrim(realpath($sourceDir), DIRECTORY_SEPARATOR);
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($sourceDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($it as $item) {
            $rel = substr($item->getPathname(), strlen($sourceDir) + 1);
            $item->isDir() ? $zip->addEmptyDir($rel) : $zip->addFile($item->getPathname(), $rel);
        }
        $zip->close();
    }

    /** Path of the zip an older version kept for a multi-file share. */
    private function zipPath(Share $share): string
    {
        return storage_path('app/shares/' . $share->user_id . '/' . $share->long_id . '.zip');
    }

    /**
     * Download the whole share and return what is in the zip that comes
     * back, as entry name => content.
     */
    private function downloadedZip(Share $share): array
    {
        $response = $this->get("/api/shares/{$share->long_id}/download");
        $response->assertStatus(200);
        $this->assertStringContainsString('zip', $response->headers->get('Content-Type', ''),
            'Download-all must serve a zip content type');

        $body = $response->streamedContent();
        $this->assertEquals((int) $response->headers->get('Content-Length'), strlen($body),
            'Content-Length must match the bytes sent');

        $tmp = tempnam(sys_get_temp_dir(), 'erugo-zip-test');
        file_put_contents($tmp, $body);
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($tmp, ZipArchive::CHECKCONS) === true, 'Downloaded zip must be openable');
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entries[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }
        $zip->close();
        unlink($tmp);

        return $entries;
    }

    private function recursiveDelete(string $path): void
    {
        if (!file_exists($path)) {
            return;
        }
        if (!is_dir($path)) {
            unlink($path);
            return;
        }
        foreach (array_diff(scandir($path), ['.', '..']) as $item) {
            $this->recursiveDelete($path . '/' . $item);
        }
        rmdir($path);
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Nothing to wait for after adding files
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * There is no zip to rebuild, so the share stays 'ready' and its files
     * download straight after more are added.
     */
    public function test_individual_file_downloads_straight_after_adding_files(): void
    {
        $owner  = $this->makeUser();
        $share  = $this->makeShareWithDiskFiles($owner, [
            ['name' => 'alpha.txt', 'content' => 'alpha'],
            ['name' => 'beta.txt',  'content' => 'beta'],
        ]);
        $upload = $this->makeUploadSession($owner, 'gamma.txt', 'gamma');

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/shares/{$share->id}/add-files", ['uploadIds' => [$upload]]);

        $share->refresh();
        $this->assertEquals('ready', $share->status);

        $response = $this->get("/api/shares/{$share->long_id}/download/file/alpha.txt");
        $response->assertStatus(200);
        $this->assertEquals('alpha', $response->streamedContent());
    }

    public function test_download_all_works_straight_after_adding_files(): void
    {
        $owner  = $this->makeUser();
        $share  = $this->makeShareWithDiskFiles($owner, [
            ['name' => 'one.txt', 'content' => 'one'],
            ['name' => 'two.txt', 'content' => 'two'],
        ]);
        $upload = $this->makeUploadSession($owner, 'three.txt', 'three');

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/shares/{$share->id}/add-files", ['uploadIds' => [$upload]]);

        $share->refresh();
        $this->assertEquals('ready', $share->status);

        $entries = $this->downloadedZip($share);
        ksort($entries);
        $this->assertSame(['one.txt' => 'one', 'three.txt' => 'three', 'two.txt' => 'two'], $entries);
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Single-file share → multi-file happy path
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * After adding a file to a single-file share, the share must still be
     * 'ready'.
     */
    public function test_add_file_to_single_file_share_transitions_to_ready(): void
    {
        $owner  = $this->makeUser();
        $share  = $this->makeShareWithDiskFiles($owner, [
            ['name' => 'original.txt', 'content' => 'original content'],
        ]);
        $upload = $this->makeUploadSession($owner, 'second.txt', 'second content');

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/shares/{$share->id}/add-files", ['uploadIds' => [$upload]])
            ->assertStatus(200)
            ->assertJsonPath('status', 'success');

        $share->refresh();
        $this->assertEquals('ready', $share->status,
            'Share must stay ready: nothing is zipped ahead of time');
        $this->assertEquals(2, $share->file_count);
    }

    /**
     * The original file must still be downloadable after adding a second file.
     * Its content must not be empty (zero bytes = streaming bug).
     */
    public function test_original_file_downloadable_after_adding_second_file(): void
    {
        $owner  = $this->makeUser();
        $share  = $this->makeShareWithDiskFiles($owner, [
            ['name' => 'original.txt', 'content' => 'original content'],
        ]);
        $upload = $this->makeUploadSession($owner, 'second.txt', 'second content');

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/shares/{$share->id}/add-files", ['uploadIds' => [$upload]]);

        $share->refresh();
        $this->assertEquals('ready', $share->status);

        $response = $this->get("/api/shares/{$share->long_id}/download/file/original.txt");
        $response->assertStatus(200);

        $body = $response->streamedContent();
        $this->assertNotEmpty($body,
            'Downloaded original file must not be empty after share becomes multi-file');
        $this->assertEquals('original content', $body,
            'Downloaded bytes must exactly match what was originally stored');
    }

    /**
     * The newly added file must be individually downloadable with correct bytes.
     */
    public function test_added_file_downloadable_individually_after_ready(): void
    {
        $owner  = $this->makeUser();
        $share  = $this->makeShareWithDiskFiles($owner, [
            ['name' => 'original.txt', 'content' => 'original content'],
        ]);
        $upload = $this->makeUploadSession($owner, 'second.txt', 'second content');

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/shares/{$share->id}/add-files", ['uploadIds' => [$upload]]);

        $share->refresh();
        $this->assertEquals('ready', $share->status);

        $response = $this->get("/api/shares/{$share->long_id}/download/file/second.txt");
        $response->assertStatus(200);

        $body = $response->streamedContent();
        $this->assertEquals('second content', $body,
            'Newly added file must serve correct bytes — empty/zero bytes means a zip streaming bug');
    }

    /**
     * Content-Length must match the actual bytes streamed.
     * A mismatch causes browsers to truncate downloads to zero bytes.
     */
    public function test_content_length_header_matches_actual_bytes(): void
    {
        $fileContent = str_repeat('x', 1024); // 1 KiB of known data
        $owner  = $this->makeUser();
        $share  = $this->makeShareWithDiskFiles($owner, [
            ['name' => 'base.txt', 'content' => 'base'],
        ]);
        $upload = $this->makeUploadSession($owner, 'sized.txt', $fileContent);

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/shares/{$share->id}/add-files", ['uploadIds' => [$upload]]);

        $share->refresh();
        $this->assertEquals('ready', $share->status);

        $response = $this->get("/api/shares/{$share->long_id}/download/file/sized.txt");
        $response->assertStatus(200);

        $body            = $response->streamedContent();
        $declaredLength  = (int) $response->headers->get('Content-Length', '-1');

        $this->assertEquals(strlen($fileContent), strlen($body),
            'Actual bytes received must equal the file size written');

        if ($declaredLength >= 0) {
            $this->assertEquals(strlen($body), $declaredLength,
                'Content-Length must match actual bytes — mismatch causes zero-byte downloads');
        }
    }

    /**
     * Download-all must return 200 with Content-Type application/zip and
     * a valid zip that contains every file.
     */
    public function test_download_all_zip_is_valid_and_contains_all_files(): void
    {
        $owner  = $this->makeUser();
        $share  = $this->makeShareWithDiskFiles($owner, [
            ['name' => 'first.txt', 'content' => 'first'],
        ]);
        $upload = $this->makeUploadSession($owner, 'second.txt', 'second');

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/shares/{$share->id}/add-files", ['uploadIds' => [$upload]]);

        $share->refresh();
        $this->assertEquals('ready', $share->status);

        $entries = array_keys($this->downloadedZip($share));

        $this->assertContains('first.txt', $entries,  'Zip must contain the original file');
        $this->assertContains('second.txt', $entries, 'Zip must contain the newly added file');
        $this->assertFileDoesNotExist($this->zipPath($share), 'No zip is kept on disk');
    }

    /**
     * The downloaded zip must contain files with the exact content that was uploaded.
     */
    public function test_zip_content_integrity_after_add_files(): void
    {
        $originalContent = 'original file data 12345';
        $addedContent    = 'added file data 67890';

        $owner  = $this->makeUser();
        $share  = $this->makeShareWithDiskFiles($owner, [
            ['name' => 'orig.txt', 'content' => $originalContent],
        ]);
        $upload = $this->makeUploadSession($owner, 'added.txt', $addedContent);

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/shares/{$share->id}/add-files", ['uploadIds' => [$upload]]);

        $share->refresh();
        $this->assertEquals('ready', $share->status);

        $entries = $this->downloadedZip($share);

        $this->assertEquals($originalContent, $entries['orig.txt'] ?? null,
            'Original file content inside zip must be intact');
        $this->assertEquals($addedContent, $entries['added.txt'] ?? null,
            'Added file content inside zip must be intact');
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Multi-file share → add more files
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Adding a file to a share that already has 2+ files must leave all
     * files (old + new) must be individually downloadable.
     */
    public function test_add_file_to_multi_file_share_keeps_all_files_downloadable(): void
    {
        $owner  = $this->makeUser();
        $share  = $this->makeShareWithDiskFiles($owner, [
            ['name' => 'one.txt', 'content' => 'one'],
            ['name' => 'two.txt', 'content' => 'two'],
        ]);
        $upload = $this->makeUploadSession($owner, 'three.txt', 'three');

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/shares/{$share->id}/add-files", ['uploadIds' => [$upload]])
            ->assertStatus(200);

        $share->refresh();
        $this->assertEquals('ready', $share->status);
        $this->assertEquals(3, $share->file_count);

        foreach (['one.txt' => 'one', 'two.txt' => 'two', 'three.txt' => 'three'] as $name => $expectedContent) {
            $response = $this->get("/api/shares/{$share->long_id}/download/file/{$name}");
            $this->assertEquals(200, $response->getStatusCode(),
                "File {$name} must return 200 after adding a file");
            $this->assertEquals($expectedContent, $response->streamedContent(),
                "File {$name} content must be correct");
        }
    }

    /**
     * A share still packed in a zip from an older version is unpacked when
     * files are added, and the old zip is removed: it would be missing the
     * new file.
     */
    public function test_old_zip_is_unpacked_and_removed_when_adding_a_file(): void
    {
        $owner  = $this->makeUser();
        $share  = $this->makeShareWithDiskFiles($owner, [
            ['name' => 'a.txt', 'content' => 'aaa'],
            ['name' => 'b.txt', 'content' => 'bbb'],
        ]);

        $zipPath = $this->zipPath($share);
        $this->assertFileExists($zipPath, 'Precondition: initial zip must exist');
        // As an older version left it: the zip and no folder.
        $this->recursiveDelete(storage_path('app/shares/' . $share->path));

        $upload = $this->makeUploadSession($owner, 'c.txt', 'ccc');
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/shares/{$share->id}/add-files", ['uploadIds' => [$upload]])
            ->assertStatus(200);

        clearstatcache();
        $this->assertFileDoesNotExist($zipPath, 'The old zip must go once its files are unpacked');

        $entries = $this->downloadedZip($share);
        ksort($entries);
        $this->assertSame(['a.txt' => 'aaa', 'b.txt' => 'bbb', 'c.txt' => 'ccc'], $entries);
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Do-no-harm: failure scenarios
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Adding a file must never lose the File record of one that was there.
     */
    public function test_file_records_are_preserved_after_add_files(): void
    {
        $owner = $this->makeUser();

        $share  = $this->makeShareWithDiskFiles($owner, [
            ['name' => 'existing.txt', 'content' => 'keep me'],
        ]);
        $upload = $this->makeUploadSession($owner, 'new.txt', 'new data');

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/shares/{$share->id}/add-files", ['uploadIds' => [$upload]])
            ->assertStatus(200);

        $fileCount = File::where('share_id', $share->id)->count();
        $this->assertEquals(2, $fileCount,
            'Both File records must exist after add-files — file records must never be lost');
    }

    /**
     * After adding a file, both files stay loose in the share folder and no
     * zip is built on disk.
     */
    public function test_added_files_stay_loose_and_no_zip_is_built(): void
    {
        $owner  = $this->makeUser();
        $share  = $this->makeShareWithDiskFiles($owner, [
            ['name' => 'keep-me.txt', 'content' => 'do not lose this'],
        ]);
        $upload = $this->makeUploadSession($owner, 'also-keep.txt', 'also important');

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/shares/{$share->id}/add-files", ['uploadIds' => [$upload]])
            ->assertStatus(200);

        $folder = storage_path('app/shares/' . $share->path);
        $this->assertStringEqualsFile($folder . '/keep-me.txt', 'do not lose this');
        $this->assertStringEqualsFile($folder . '/also-keep.txt', 'also important');
        $this->assertFileDoesNotExist($this->zipPath($share));
    }

    /**
     * An incomplete (mid-flight) upload session must be rejected.
     * Accepting partial data would silently truncate files in the share.
     */
    public function test_incomplete_upload_session_is_rejected(): void
    {
        $owner = $this->makeUser();
        $share = $this->makeShareWithDiskFiles($owner, [
            ['name' => 'existing.txt', 'content' => 'existing'],
        ]);

        $uploadId = Str::random(16);
        $file = File::create([
            'name'      => 'partial.txt',
            'size'      => 1024,
            'type'      => 'text/plain',
            'share_id'  => null,
            'temp_path' => 'uploads/' . $uploadId,
            'full_path' => null,
        ]);
        UploadSession::create([
            'upload_id'       => $uploadId,
            'user_id'         => $owner->id,
            'filename'        => 'partial.txt',
            'filesize'        => 1024,
            'filetype'        => 'text/plain',
            'total_chunks'    => 4,
            'chunks_received' => 2, // NOT complete
            'status'          => 'uploading',
            'file_id'         => $file->id,
        ]);

        $response = $this->actingAs($owner, 'sanctum')
            ->postJson("/api/shares/{$share->id}/add-files", [
                'uploadIds' => [$uploadId],
            ]);

        $this->assertNotEquals(200, $response->getStatusCode(),
            'Incomplete upload must be rejected — accepting partial data corrupts the share');
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Zip integrity
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * The downloaded zip must pass ZipArchive's consistency check (done in
     * downloadedZip) and hold an entry for every File record.
     */
    public function test_downloaded_zip_has_an_entry_for_every_file(): void
    {
        $owner  = $this->makeUser();
        $share  = $this->makeShareWithDiskFiles($owner, [
            ['name' => 'a.txt', 'content' => 'aaaa'],
        ]);
        $upload = $this->makeUploadSession($owner, 'b.txt', 'bbbb');

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/shares/{$share->id}/add-files", ['uploadIds' => [$upload]]);

        $share->refresh();
        $this->assertEquals('ready', $share->status,
            'Precondition: share must be ready');

        $entries = $this->downloadedZip($share);

        $share->load('files');
        foreach ($share->files as $file) {
            $entry = $file->full_path ? $file->full_path . '/' . $file->name : $file->name;
            $this->assertArrayHasKey($entry, $entries,
                "File '{$entry}' (id={$file->id}) must be present in the zip archive");
        }
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Corner cases
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Requesting a file that does not exist in the share must return 404, not
     * empty data or a server crash.
     */
    public function test_download_nonexistent_file_from_zip_returns_404(): void
    {
        $owner  = $this->makeUser();
        $share  = $this->makeShareWithDiskFiles($owner, [
            ['name' => 'real.txt', 'content' => 'real'],
        ]);
        $upload = $this->makeUploadSession($owner, 'second.txt', 'second');

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/shares/{$share->id}/add-files", ['uploadIds' => [$upload]]);

        $share->refresh();
        $this->assertEquals('ready', $share->status);

        $this->get("/api/shares/{$share->long_id}/download/file/does-not-exist.txt")
            ->assertStatus(404);
    }

    /**
     * Downloading from an expired share must be rejected — expiration is a
     * security boundary.
     */
    public function test_download_file_from_expired_share_is_rejected(): void
    {
        $owner = $this->makeUser();
        $share = $this->makeShareWithDiskFiles($owner, [
            ['name' => 'one.txt', 'content' => 'one'],
        ], [
            'expires_at' => Carbon::now()->subHour(),
        ]);
        // Single-file expired share — download() redirects; downloadFile() returns 410
        $response = $this->get("/api/shares/{$share->long_id}/download/file/one.txt");
        $this->assertNotEquals(200, $response->getStatusCode(),
            'Downloading from an expired share must be rejected');
    }

    /**
     * File count and share size must be accurate after adding files.
     */
    public function test_file_count_and_size_updated_after_adding_file(): void
    {
        $originalContent = str_repeat('o', 200);
        $addedContent    = str_repeat('a', 300);

        $owner  = $this->makeUser();
        $share  = $this->makeShareWithDiskFiles($owner, [
            ['name' => 'orig.txt', 'content' => $originalContent],
        ]);
        $upload = $this->makeUploadSession($owner, 'new.txt', $addedContent);

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/shares/{$share->id}/add-files", ['uploadIds' => [$upload]]);

        $share->refresh();
        $this->assertEquals(2, $share->file_count,
            'file_count must be incremented after adding a file');
        $this->assertEquals(strlen($originalContent) + strlen($addedContent), $share->size,
            'share size must be sum of all file sizes');
    }

    /**
     * The upload session must be cleaned up after files are successfully
     * attached to the share — orphaned sessions accumulate and waste storage.
     */
    public function test_upload_session_deleted_after_add_files(): void
    {
        $owner  = $this->makeUser();
        $share  = $this->makeShareWithDiskFiles($owner, [
            ['name' => 'base.txt', 'content' => 'base'],
        ]);
        $upload = $this->makeUploadSession($owner, 'extra.txt', 'extra');

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/shares/{$share->id}/add-files", ['uploadIds' => [$upload]]);

        $this->assertNull(
            UploadSession::where('upload_id', $upload)->first(),
            'Upload session must be removed after files are attached to the share'
        );
    }

    /**
     * An admin must be able to add files to any user's share.
     */
    public function test_admin_can_add_files_to_any_share(): void
    {
        $owner  = $this->makeUser();
        $admin  = $this->makeUser(admin: true);
        $share  = $this->makeShareWithDiskFiles($owner, [
            ['name' => 'owner-file.txt', 'content' => 'owner data'],
        ]);
        $upload = $this->makeUploadSession($admin, 'admin-file.txt', 'admin data');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/shares/{$share->id}/add-files", [
                'uploadIds' => [$upload],
                'filePaths' => [$upload => 'admin-file.txt'],
            ])
            ->assertStatus(200);

        $share->refresh();
        $this->assertEquals(2, $share->file_count);
    }

    /**
     * A non-owner, non-admin must be unable to add files to another user's
     * share even with a valid upload session.
     */
    public function test_non_owner_cannot_add_files(): void
    {
        $owner  = $this->makeUser();
        $other  = $this->makeUser();
        $share  = $this->makeShareWithDiskFiles($owner, [
            ['name' => 'secret.txt', 'content' => 'secret'],
        ]);
        $upload = $this->makeUploadSession($other, 'attacker.txt', 'attack');

        $response = $this->actingAs($other, 'sanctum')
            ->postJson("/api/shares/{$share->id}/add-files", [
                'uploadIds' => [$upload],
            ]);

        $this->assertEquals(401, $response->getStatusCode());

        $share->refresh();
        $this->assertEquals(1, $share->file_count,
            'File count must be unchanged after a rejected add-files attempt');
    }
}
