<?php

namespace Tests\Feature;

use App\Jobs\ComputeFileChecksums;
use App\Jobs\ConvertZippedShares;
use App\Models\File;
use App\Models\Share;
use App\Models\User;
use App\Support\StoredZip;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Shares keep their files loose and a zip is written as it is downloaded:
 * the whole share, or the files picked. With every file's CRC32 known the
 * zip can be fetched in pieces, so a broken download resumes. Shares still
 * packed in a zip by an older version keep working until they are unpacked.
 */
class StreamedZipDownloadTest extends TestCase
{
    use RefreshDatabase;

    private array $createdDirs = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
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

    private function makeUser(): User
    {
        return User::createAccount([
            'name' => 'Owner',
            'email' => 'owner' . Str::random(6) . '@example.com',
            'password' => 'password',
        ], ['active' => true]);
    }

    /**
     * A share with real files on disk. $files maps relative path => content.
     * With $zipOnly the files are only in a zip beside where the folder
     * would be, which is how older versions stored a multi-file share.
     */
    private function makeShare(array $files, array $attrs = [], bool $zipOnly = false, ?User $owner = null): Share
    {
        $owner ??= $this->makeUser();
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
            'expires_at' => now()->addDays(7),
            'status' => 'ready',
        ]);

        if ($zipOnly) {
            @mkdir(dirname($dir), 0755, true);
            $archive = new \ZipArchive();
            $archive->open($dir . '.zip', \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
            foreach ($files as $relative => $content) {
                $archive->addFromString($relative, $content);
            }
            $archive->close();
        }

        foreach ($files as $relative => $content) {
            if (!$zipOnly) {
                $full = $dir . '/' . $relative;
                if (!is_dir(dirname($full))) {
                    mkdir(dirname($full), 0755, true);
                }
                file_put_contents($full, $content);
            }
            $folder = trim(dirname($relative), '.');
            File::create([
                'name' => basename($relative),
                'original_name' => basename($relative),
                'size' => strlen($content),
                'type' => 'text/plain',
                'share_id' => $share->id,
                'full_path' => $folder !== '' ? $folder : null,
                'storage_id' => (string) Str::uuid(),
            ]);
        }

        return $share->fresh(['files']);
    }

    /** What a zip holds, as entry name => content. Fails if the zip isn't consistent. */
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

    // ── the zip writer on its own ───────────────────────────────────────────

    private function writerEntries(bool $withCrc): array
    {
        $dir = storage_path('app/shares/zipwriter-' . Str::random(6));
        mkdir($dir, 0755, true);
        $this->createdDirs[] = $dir;

        $entries = [];
        $contents = ['a.txt' => 'hello', 'empty.bin' => '', 'big.bin' => random_bytes(200000), 'dir/ünï.txt' => 'ü'];
        foreach ($contents as $name => $content) {
            $path = $dir . '/' . md5($name);
            file_put_contents($path, $content);
            $entries[] = [
                'name' => $name,
                'path' => $path,
                'size' => strlen($content),
                'crc' => $withCrc ? crc32($content) : null,
                'mtime' => 1765000000,
            ];
        }

        return [$entries, $contents];
    }

    private function sendAll(StoredZip $zip, int $start = 0, ?int $end = null): string
    {
        $bytes = '';
        $zip->send($start, $end, function (string $chunk) use (&$bytes) {
            $bytes .= $chunk;
        });

        return $bytes;
    }

    public function test_writer_makes_a_valid_zip_of_the_size_it_promised_when_checksums_are_known(): void
    {
        [$entries, $contents] = $this->writerEntries(true);
        $zip = new StoredZip($entries);

        $bytes = $this->sendAll($zip);

        $this->assertTrue($zip->resumable());
        $this->assertSame($zip->size(), strlen($bytes));
        ksort($contents);
        $this->assertSame($contents, $this->unzip($bytes));
    }

    public function test_writer_hashes_files_on_the_way_out_when_checksums_are_not_known(): void
    {
        [$entries, $contents] = $this->writerEntries(false);
        $zip = new StoredZip($entries);

        $bytes = $this->sendAll($zip);

        $this->assertFalse($zip->resumable());
        $this->assertSame($zip->size(), strlen($bytes));
        ksort($contents);
        $this->assertSame($contents, $this->unzip($bytes));
        $this->assertSame(array_map('crc32', array_values($this->writerContentsInOrder($entries))), array_values($zip->computedCrcs()));
    }

    private function writerContentsInOrder(array $entries): array
    {
        return array_map(fn ($entry) => file_get_contents($entry['path']), $entries);
    }

    public function test_writer_sends_any_slice_exactly_as_it_appears_in_the_whole_zip(): void
    {
        [$entries] = $this->writerEntries(true);
        $zip = new StoredZip($entries);
        $whole = $this->sendAll($zip);
        $size = strlen($whole);

        $ranges = [[0, 0], [$size - 1, $size - 1], [29, 31], [1, $size - 2], [intdiv($size, 2), null]];
        mt_srand(11);
        for ($i = 0; $i < 60; $i++) {
            $start = mt_rand(0, $size - 1);
            $ranges[] = [$start, mt_rand($start, $size - 1)];
        }

        foreach ($ranges as [$start, $end]) {
            $this->assertSame(
                substr($whole, $start, ($end ?? $size - 1) - $start + 1),
                $this->sendAll($zip, $start, $end),
                "bytes $start-" . ($end ?? 'end')
            );
        }
    }

    // ── downloading a share ─────────────────────────────────────────────────

    public function test_multi_file_share_downloads_as_a_zip_without_one_on_disk(): void
    {
        $share = $this->makeShare(['a.txt' => 'aaa', 'sub/b.txt' => 'bbb']);

        $response = $this->get("/api/shares/{$share->long_id}/download");

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/zip');
        $this->assertStringContainsString('Holiday photos.zip', $response->headers->get('Content-Disposition'));
        $body = $response->streamedContent();
        $this->assertSame((int) $response->headers->get('Content-Length'), strlen($body));
        $this->assertSame(['a.txt' => 'aaa', 'sub/b.txt' => 'bbb'], $this->unzip($body));
        $this->assertFileDoesNotExist($share->folderPath() . '.zip');
        $this->assertSame(1, $share->fresh()->download_count);
    }

    public function test_zip_uses_the_names_files_were_uploaded_with_and_keeps_clashes_apart(): void
    {
        $share = $this->makeShare(['report_1_.txt' => 'one', 'Report.txt' => 'two', 'x/report.txt' => 'three']);
        $share->files->firstWhere('name', 'report_1_.txt')->update(['original_name' => 'report.txt']);
        $share->files->firstWhere('name', 'Report.txt')->update(['original_name' => 'Report.txt']);

        $entries = $this->unzip($this->get("/api/shares/{$share->long_id}/download")->streamedContent());

        $this->assertSame(['Report (2).txt' => 'two', 'report.txt' => 'one', 'x/report.txt' => 'three'], $entries);
    }

    public function test_first_download_saves_checksums_and_the_next_one_can_be_fetched_in_pieces(): void
    {
        $share = $this->makeShare(['a.txt' => str_repeat('a', 5000), 'b.txt' => str_repeat('b', 7000)]);

        $first = $this->get("/api/shares/{$share->long_id}/download");
        $this->assertSame('none', $first->headers->get('Accept-Ranges'));
        $first->streamedContent();

        $this->assertSame(crc32(str_repeat('a', 5000)), (int) $share->files[0]->fresh()->crc32);

        $second = $this->get("/api/shares/{$share->long_id}/download");
        $this->assertSame('bytes', $second->headers->get('Accept-Ranges'));
        $whole = $second->streamedContent();

        $part = $this->get("/api/shares/{$share->long_id}/download", ['Range' => 'bytes=6000-']);
        $part->assertStatus(206);
        $part->assertHeader('Content-Range', 'bytes 6000-' . (strlen($whole) - 1) . '/' . strlen($whole));
        $this->assertSame(substr($whole, 6000), $part->streamedContent());
    }

    public function test_checksum_job_fills_in_what_is_missing(): void
    {
        $share = $this->makeShare(['a.txt' => 'aaa', 'b.txt' => 'bbb']);

        (new ComputeFileChecksums($share->id))->handle();

        $this->assertSame([crc32('aaa'), crc32('bbb')], $share->files()->orderBy('id')->pluck('crc32')->map(fn ($c) => (int) $c)->all());
        $this->assertSame('bytes', $this->get("/api/shares/{$share->long_id}/download")->headers->get('Accept-Ranges'));
    }

    public function test_resuming_does_not_count_again_and_works_after_the_last_allowed_download(): void
    {
        $share = $this->makeShare(['a.txt' => str_repeat('a', 5000), 'b.txt' => str_repeat('b', 7000)], ['download_limit' => 1]);
        (new ComputeFileChecksums($share->id))->handle();

        $first = $this->get("/api/shares/{$share->long_id}/download");
        $first->assertOk();
        $whole = $first->streamedContent();
        $etag = $first->headers->get('ETag');
        $this->assertSame(1, $share->fresh()->download_count);

        // The browser lost the connection and asks for the rest.
        $rest = $this->get("/api/shares/{$share->long_id}/download", ['Range' => 'bytes=4000-', 'If-Range' => $etag]);
        $rest->assertStatus(206);
        $this->assertSame(substr($whole, 4000), $rest->streamedContent());
        $this->assertSame(1, $share->fresh()->download_count);

        // Without the ticket from the first download, the limit holds.
        $this->get("/api/shares/{$share->long_id}/download", ['Range' => 'bytes=4000-'])->assertRedirect();
        $this->get("/api/shares/{$share->long_id}/download", ['Range' => 'bytes=4000-', 'If-Range' => '"made-up"'])->assertRedirect();
        $this->get("/api/shares/{$share->long_id}/download")->assertRedirect();
        $this->assertSame(1, $share->fresh()->download_count);
    }

    public function test_a_resume_ticket_stops_working_when_the_share_changes(): void
    {
        $share = $this->makeShare(['a.txt' => str_repeat('a', 5000), 'b.txt' => str_repeat('b', 7000)]);
        (new ComputeFileChecksums($share->id))->handle();

        $first = $this->get("/api/shares/{$share->long_id}/download");
        $first->streamedContent();
        $etag = $first->headers->get('ETag');

        file_put_contents($share->folderPath() . '/c.txt', 'ccc');
        File::create(['name' => 'c.txt', 'original_name' => 'c.txt', 'size' => 3, 'type' => 'text/plain', 'share_id' => $share->id, 'crc32' => crc32('ccc')]);

        // The zip is different now, so the whole of the new one is sent.
        $again = $this->get("/api/shares/{$share->long_id}/download", ['Range' => 'bytes=4000-', 'If-Range' => $etag]);
        $again->assertOk();
        $this->assertCount(3, $this->unzip($again->streamedContent()));
        $this->assertSame(2, $share->fresh()->download_count);
    }

    public function test_a_single_file_resumes_without_counting_again(): void
    {
        $share = $this->makeShare(['only.txt' => str_repeat('x', 9000)], ['download_limit' => 1]);

        $first = $this->get("/api/shares/{$share->long_id}/download");
        $first->assertOk();
        $etag = $first->headers->get('ETag');
        $this->assertNotEmpty($etag);

        $rest = $this->get("/api/shares/{$share->long_id}/download", ['Range' => 'bytes=8000-', 'If-Range' => $etag]);
        $rest->assertStatus(206);
        $this->assertSame(str_repeat('x', 1000), $rest->streamedContent());
        $this->assertSame(1, $share->fresh()->download_count);
    }

    // ── downloading some of a share ─────────────────────────────────────────

    public function test_selected_files_download_as_a_zip_of_just_those(): void
    {
        $share = $this->makeShare(['a.txt' => 'aaa', 'b.txt' => 'bbb', 'sub/c.txt' => 'ccc']);
        $ids = $this->fileId($share, 'a.txt') . ',' . $this->fileId($share, 'c.txt');

        $response = $this->get("/api/shares/{$share->long_id}/download?files={$ids}");

        $response->assertOk();
        $this->assertSame(['a.txt' => 'aaa', 'sub/c.txt' => 'ccc'], $this->unzip($response->streamedContent()));
        $this->assertSame(1, $share->fresh()->download_count);
    }

    public function test_selection_can_be_posted_as_an_array_with_the_password(): void
    {
        $share = $this->makeShare(['a.txt' => 'aaa', 'b.txt' => 'bbb', 'c.txt' => 'ccc'], ['password' => bcrypt('secret')]);

        $this->post("/api/shares/{$share->long_id}/download", ['files' => [$this->fileId($share, 'b.txt'), $this->fileId($share, 'c.txt')]])
            ->assertRedirect();

        $response = $this->post("/api/shares/{$share->long_id}/download", [
            'password' => 'secret',
            'files' => [$this->fileId($share, 'b.txt'), $this->fileId($share, 'c.txt')],
        ]);

        $response->assertOk();
        $this->assertSame(['b.txt' => 'bbb', 'c.txt' => 'ccc'], $this->unzip($response->streamedContent()));
    }

    public function test_one_selected_file_downloads_as_itself(): void
    {
        $share = $this->makeShare(['a.txt' => 'aaa', 'b.txt' => 'bbb']);

        $response = $this->get("/api/shares/{$share->long_id}/download?files=" . $this->fileId($share, 'b.txt'));

        $response->assertOk();
        $this->assertStringContainsString('b.txt', $response->headers->get('Content-Disposition'));
        $this->assertSame('bbb', $response->streamedContent());
    }

    public function test_files_of_another_share_cannot_be_selected(): void
    {
        $share = $this->makeShare(['a.txt' => 'aaa', 'b.txt' => 'bbb']);
        $other = $this->makeShare(['secret.txt' => 'secret', 'more.txt' => 'more']);
        $foreign = $this->fileId($other, 'secret.txt');

        // Only foreign ids: nothing to send.
        $this->get("/api/shares/{$share->long_id}/download?files={$foreign}")->assertRedirect();
        $this->assertSame(0, $share->fresh()->download_count);

        // Mixed in with one of its own: the foreign one is left out.
        $response = $this->get("/api/shares/{$share->long_id}/download?files={$foreign}," . $this->fileId($share, 'a.txt'));
        $response->assertOk();
        $this->assertSame('aaa', $response->streamedContent());
    }

    public function test_app_api_downloads_a_selection(): void
    {
        $share = $this->makeShare(['a.txt' => 'aaa', 'b.txt' => 'bbb', 'c.txt' => 'ccc']);
        $ids = $this->fileId($share, 'a.txt') . ',' . $this->fileId($share, 'b.txt');

        $response = $this->get("/api/app/v1/shares/{$share->long_id}/download?files={$ids}");

        $response->assertOk();
        $this->assertSame(['a.txt' => 'aaa', 'b.txt' => 'bbb'], $this->unzip($response->streamedContent()));

        $this->getJson("/api/app/v1/shares/{$share->long_id}/download?files=999999")
            ->assertStatus(404)
            ->assertJsonPath('code', 'FILE_NOT_FOUND');
    }

    public function test_a_share_with_a_file_missing_from_disk_does_not_send_a_partial_zip(): void
    {
        $this->withoutVite();
        $share = $this->makeShare(['a.txt' => 'aaa', 'b.txt' => 'bbb']);
        unlink($share->folderPath() . '/b.txt');

        $response = $this->get("/api/shares/{$share->long_id}/download");

        $this->assertStringNotContainsString('zip', (string) $response->headers->get('Content-Type'));
        $this->assertSame(0, $share->fresh()->download_count);

        // The file that is there still downloads.
        $this->assertSame('aaa', $this->get("/api/shares/{$share->long_id}/download/file/a.txt")->streamedContent());
    }

    // ── shares still packed in a zip by an older version ────────────────────

    public function test_zip_only_share_still_downloads_whole_in_part_and_by_file(): void
    {
        $share = $this->makeShare(['a.txt' => 'aaa', 'b.txt' => 'bbb', 'sub/c.txt' => 'ccc'], zipOnly: true);

        $whole = $this->get("/api/shares/{$share->long_id}/download");
        $whole->assertOk();
        $this->assertSame(['a.txt' => 'aaa', 'b.txt' => 'bbb', 'sub/c.txt' => 'ccc'], $this->unzip($whole->streamedContent()));

        $ids = $this->fileId($share, 'a.txt') . ',' . $this->fileId($share, 'c.txt');
        $some = $this->get("/api/shares/{$share->long_id}/download?files={$ids}");
        $some->assertOk();
        $this->assertSame('bytes', $some->headers->get('Accept-Ranges'));
        $this->assertSame(['a.txt' => 'aaa', 'sub/c.txt' => 'ccc'], $this->unzip($some->streamedContent()));

        $this->assertSame('ccc', $this->get("/api/shares/{$share->long_id}/download/file/sub/c.txt")->streamedContent());

        // Nothing was unpacked along the way.
        $this->assertFileExists($share->folderPath() . '.zip');
        $this->assertDirectoryDoesNotExist($share->folderPath());
    }

    public function test_unpacking_puts_the_files_back_keeps_their_checksums_and_removes_the_zip(): void
    {
        $share = $this->makeShare(['a.txt' => 'aaa', 'sub/b.txt' => 'bbb'], zipOnly: true);

        $this->assertTrue($share->unpackZip());

        $this->assertStringEqualsFile($share->folderPath() . '/a.txt', 'aaa');
        $this->assertStringEqualsFile($share->folderPath() . '/sub/b.txt', 'bbb');
        $this->assertFileDoesNotExist($share->folderPath() . '.zip');
        $this->assertSame([crc32('aaa'), crc32('bbb')], $share->files()->orderBy('id')->pluck('crc32')->map(fn ($c) => (int) $c)->all());

        $response = $this->get("/api/shares/{$share->long_id}/download");
        $this->assertSame('bytes', $response->headers->get('Accept-Ranges'));
        $this->assertSame(['a.txt' => 'aaa', 'sub/b.txt' => 'bbb'], $this->unzip($response->streamedContent()));
    }

    public function test_unpacking_leaves_the_zip_alone_when_a_file_is_not_in_it(): void
    {
        $share = $this->makeShare(['a.txt' => 'aaa', 'b.txt' => 'bbb'], zipOnly: true);
        File::create(['name' => 'lost.txt', 'original_name' => 'lost.txt', 'size' => 4, 'type' => 'text/plain', 'share_id' => $share->id]);

        $this->assertFalse($share->unpackZip());

        $this->assertFileExists($share->folderPath() . '.zip');
        $this->assertFileDoesNotExist($share->folderPath() . '/a.txt');
    }

    public function test_unpacking_a_clone_links_to_the_files_of_the_share_it_came_from(): void
    {
        $owner = $this->makeUser();
        $original = $this->makeShare(['a.txt' => 'aaa', 'b.txt' => 'bbb'], zipOnly: true, owner: $owner);
        $clone = $this->makeShare(['a.txt' => 'aaa', 'b.txt' => 'bbb'], zipOnly: true, owner: $owner);
        foreach ($clone->files as $file) {
            $file->update(['storage_id' => $original->files->firstWhere('name', $file->name)->storage_id]);
        }

        $this->assertTrue($original->unpackZip());
        $this->assertTrue($clone->unpackZip());

        $this->assertSame(
            fileinode($original->folderPath() . '/a.txt'),
            fileinode($clone->folderPath() . '/a.txt')
        );
        $this->assertSame(crc32('aaa'), (int) $clone->files()->where('name', 'a.txt')->value('crc32'));
    }

    public function test_conversion_job_unpacks_zipped_shares_and_skips_deleted_ones(): void
    {
        $zipped = $this->makeShare(['a.txt' => 'aaa', 'b.txt' => 'bbb'], zipOnly: true);
        $deleted = $this->makeShare(['a.txt' => 'aaa', 'b.txt' => 'bbb'], ['status' => 'deleted'], zipOnly: true);
        $loose = $this->makeShare(['a.txt' => 'aaa', 'b.txt' => 'bbb']);

        (new ConvertZippedShares())->handle();

        $this->assertFileDoesNotExist($zipped->folderPath() . '.zip');
        $this->assertStringEqualsFile($zipped->folderPath() . '/b.txt', 'bbb');
        $this->assertFileExists($deleted->folderPath() . '.zip');
        // The loose share had no checksums; the job queued them (the queue runs inline in tests).
        $this->assertSame(crc32('aaa'), (int) $loose->files()->where('name', 'a.txt')->value('crc32'));

        // Running it again changes nothing.
        (new ConvertZippedShares())->handle();
        $this->assertStringEqualsFile($zipped->folderPath() . '/a.txt', 'aaa');
    }
}
