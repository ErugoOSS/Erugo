<?php

namespace Tests\Feature;

use App\Models\File;
use App\Models\Share;
use App\Models\UploadSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Uploaded files must not overwrite each other when their names collide after
 * sanitising, and macOS metadata files must not end up in a share (#238).
 */
class UploadNameCollisionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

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
        foreach (['app/shares/' . $this->user->id, 'app/uploads'] as $dir) {
            $path = storage_path($dir);
            \Illuminate\Support\Facades\File::deleteDirectory($path);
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

    /** @param array<string, string> $files relative path => content, in upload order */
    private function createShare(array $files): Share
    {
        $ids = [];
        $paths = [];
        foreach ($files as $path => $content) {
            $id = $this->upload(basename($path), $content);
            $ids[] = $id;
            $paths[$id] = $path;
        }

        $response = $this->actingAs($this->user, 'api')->postJson('/api/uploads/create-share-from-uploads', [
            'upload_id' => (string) Str::uuid(),
            'name' => 'Collision test',
            'uploadIds' => $ids,
            'filePaths' => $paths,
            'expiry_date' => now()->addDays(7)->toIso8601String(),
        ])->assertOk();

        return Share::where('long_id', $response->json('data.share.long_id'))->firstOrFail();
    }

    private function onDisk(Share $share, string $relative): ?string
    {
        $path = storage_path('app/shares/' . $share->path . '/' . $relative);
        return is_file($path) ? file_get_contents($path) : null;
    }

    public function test_appledouble_file_does_not_overwrite_the_real_file(): void
    {
        $real = '<svg xmlns="http://www.w3.org/2000/svg"></svg>';
        $share = $this->createShare([
            'folder/icon.svg' => $real,
            'folder/._icon.svg' => "\x00\x05\x16\x07Mac OS X" . str_repeat("\x00", 100),
            'folder/.DS_Store' => 'Bud1',
        ]);

        $this->assertSame($real, $this->onDisk($share, 'folder/icon.svg'));
        $this->assertSame(['icon.svg'], $share->files()->pluck('name')->all());
        $this->assertSame(1, $share->fresh()->file_count);
        $this->assertSame(0, File::whereNull('share_id')->count(), 'dropped metadata records are deleted');
    }

    public function test_names_that_collide_after_sanitising_are_both_kept(): void
    {
        $share = $this->createShare([
            'a?.txt' => 'first',
            'a_.txt' => 'second',
        ]);

        $names = $share->files()->orderBy('id')->pluck('name')->all();
        $this->assertSame(['a_.txt', 'a_-1.txt'], $names);
        $this->assertSame('first', $this->onDisk($share, 'a_.txt'));
        $this->assertSame('second', $this->onDisk($share, 'a_-1.txt'));
    }
}
