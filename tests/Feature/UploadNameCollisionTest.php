<?php

namespace Tests\Feature;

use App\Models\File;
use App\Models\Share;
use App\Models\UploadSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Uploaded files must not overwrite each other when their names collide after
 * sanitising, and macOS metadata files must not end up in a share (#238).
 * Each case runs against the web endpoint and the app API.
 */
class UploadNameCollisionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    /** Temp files and share folders this test created, removed in tearDown. */
    private array $createdPaths = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Queue::fake();
        $this->user = User::createAccount([
            'name' => 'Uploader',
            'email' => 'uploader@example.com',
            'password' => 'password',
        ], ['active' => true]);
    }

    protected function tearDown(): void
    {
        foreach ($this->createdPaths as $path) {
            if (is_dir($path)) {
                \Illuminate\Support\Facades\File::deleteDirectory($path);
            } elseif (is_file($path)) {
                unlink($path);
            }
        }
        parent::tearDown();
    }

    /**
     * A finished upload as the tusd hooks leave it: the File record carries the
     * sanitised name and the name the client sent.
     */
    private function upload(string $originalName, string $content): string
    {
        $uploadId = Str::random(32);
        $tempPath = 'uploads/' . $uploadId;
        if (!is_dir(storage_path('app/uploads'))) {
            mkdir(storage_path('app/uploads'), 0755, true);
        }
        file_put_contents(storage_path('app/' . $tempPath), $content);
        $this->createdPaths[] = storage_path('app/' . $tempPath);

        $file = File::create([
            'name' => \App\Utils\FileHelper::sanitizeFilename($originalName),
            'original_name' => $originalName,
            'size' => strlen($content),
            'type' => 'application/octet-stream',
            'temp_path' => $tempPath,
        ]);

        UploadSession::create([
            'upload_id' => $uploadId,
            'user_id' => $this->user->id,
            'filename' => $originalName,
            'filesize' => strlen($content),
            'filetype' => 'application/octet-stream',
            'total_chunks' => 1,
            'chunks_received' => 1,
            'status' => 'complete',
            'file_id' => $file->id,
        ]);

        return $uploadId;
    }

    public static function endpoints(): array
    {
        return ['web' => ['web'], 'app' => ['app']];
    }

    /** @param array<string, string> $files relative path => content, in upload order */
    private function createShare(array $files, string $endpoint): Share
    {
        $ids = [];
        $paths = [];
        foreach ($files as $path => $content) {
            $id = $this->upload(basename($path), $content);
            $ids[] = $id;
            $paths[$id] = $path;
        }

        $request = $this->actingAs($this->user, 'api');
        $response = ($endpoint === 'app'
            ? $request->postJson('/api/app/v1/uploads/create-share', [
                'name' => 'Collision test',
                'upload_ids' => $ids,
                'file_paths' => $paths,
            ])
            : $request->postJson('/api/uploads/create-share-from-uploads', [
                'upload_id' => (string) Str::uuid(),
                'name' => 'Collision test',
                'uploadIds' => $ids,
                'filePaths' => $paths,
                'expiry_date' => now()->addDays(7)->toIso8601String(),
            ]))->assertOk();

        $share = Share::where('long_id', $response->json('data.share.long_id'))->firstOrFail();
        $this->createdPaths[] = storage_path('app/shares/' . $share->path);

        return $share;
    }

    private function onDisk(Share $share, string $relative): ?string
    {
        $path = storage_path('app/shares/' . $share->path . '/' . $relative);
        return is_file($path) ? file_get_contents($path) : null;
    }

    #[DataProvider('endpoints')]
    public function test_appledouble_file_does_not_overwrite_the_real_file(string $endpoint): void
    {
        $real = '<svg xmlns="http://www.w3.org/2000/svg"></svg>';
        $share = $this->createShare([
            'folder/icon.svg' => $real,
            'folder/._icon.svg' => "\x00\x05\x16\x07Mac OS X" . str_repeat("\x00", 100),
            'folder/.DS_Store' => 'Bud1',
        ], $endpoint);

        $this->assertSame($real, $this->onDisk($share, 'folder/icon.svg'));
        $this->assertSame(['icon.svg'], $share->files()->pluck('name')->all());
        $this->assertSame(1, $share->fresh()->file_count);
        $this->assertSame(0, File::whereNull('share_id')->count(), 'dropped metadata records are deleted');
    }

    #[DataProvider('endpoints')]
    public function test_names_that_collide_after_sanitising_are_both_kept(string $endpoint): void
    {
        $share = $this->createShare([
            'a?.txt' => 'first',
            'a_.txt' => 'second',
        ], $endpoint);

        $names = $share->files()->orderBy('id')->pluck('name')->all();
        $this->assertSame(['a_.txt', 'a_-1.txt'], $names);
        $this->assertSame('first', $this->onDisk($share, 'a_.txt'));
        $this->assertSame('second', $this->onDisk($share, 'a_-1.txt'));
    }

    public function test_files_added_to_a_share_in_one_batch_do_not_replace_each_other(): void
    {
        $share = $this->createShare(['keep.txt' => 'old', 'replace.txt' => 'old'], 'web');

        $ids = [];
        foreach (['replace.txt' => 'new', 'a?.txt' => 'first', 'a_.txt' => 'second'] as $name => $content) {
            $ids[] = $this->upload($name, $content);
        }
        $this->actingAs($this->user, 'api')
            ->postJson('/api/shares/' . $share->id . '/add-files', ['uploadIds' => $ids])
            ->assertOk();

        // A file with the same name as one already in the share still replaces it.
        $this->assertSame('new', $this->onDisk($share, 'replace.txt'));
        $this->assertSame('old', $this->onDisk($share, 'keep.txt'));
        $this->assertSame('first', $this->onDisk($share, 'a_.txt'));
        $this->assertSame('second', $this->onDisk($share, 'a_-1.txt'));
        $this->assertSame(
            ['a_-1.txt', 'a_.txt', 'keep.txt', 'replace.txt'],
            $share->files()->orderBy('name')->pluck('name')->all()
        );
    }

    #[DataProvider('endpoints')]
    public function test_long_names_that_collide_stay_within_the_filename_limit(string $endpoint): void
    {
        // Both are cut to the same 255-byte name when sanitised.
        $share = $this->createShare([
            str_repeat('x', 260) . 'A.txt' => 'first',
            str_repeat('x', 260) . 'B.txt' => 'second',
        ], $endpoint);

        $names = $share->files()->orderBy('id')->pluck('name')->all();
        $this->assertCount(2, $names);
        $this->assertNotSame($names[0], $names[1]);
        foreach ($names as $name) {
            $this->assertLessThanOrEqual(255, strlen($name));
            $this->assertStringEndsWith('.txt', $name);
        }
        $this->assertSame('first', $this->onDisk($share, $names[0]));
        $this->assertSame('second', $this->onDisk($share, $names[1]));
    }
}
