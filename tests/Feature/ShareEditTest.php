<?php

namespace Tests\Feature;

use App\Models\File;
use App\Models\Share;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * A share's name and message can be changed after it was created, and its
 * files renamed, on the web and in the app API. The link stays the same.
 */
class ShareEditTest extends TestCase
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

    private function makeUser(bool $admin = false): User
    {
        return User::createAccount([
            'name' => 'Owner',
            'email' => 'user' . Str::random(6) . '@example.com',
            'password' => 'password',
        ], ['active' => true, 'admin' => $admin]);
    }

    /** $files maps relative path => content; with $zipOnly they are only in the old-style zip. */
    private function makeShare(User $owner, array $files, bool $zipOnly = false): Share
    {
        $longId = 'share-' . Str::random(8);
        $path = $owner->id . '/' . $longId;
        $dir = storage_path('app/shares/' . $path);
        $this->createdDirs[] = $dir;

        $share = Share::create([
            'user_id' => $owner->id,
            'name' => 'Project',
            'description' => 'First cut',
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
                @mkdir(dirname($full), 0755, true);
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

    private function file(Share $share, string $name): File
    {
        return $share->files()->get()->first(fn (File $f) => $f->display_name === $name);
    }

    private function bearer(User $user): array
    {
        // Each request as its own user: the guard and the JWT parser keep the last one.
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();
        $this->app['tymon.jwt.auth']->unsetToken();

        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user->fresh())];
    }

    // ── name and message ────────────────────────────────────────────────────

    public function test_owner_changes_name_and_message_and_the_link_stays(): void
    {
        $owner = $this->makeUser();
        $share = $this->makeShare($owner, ['a.txt' => 'a']);

        $this->actingAs($owner)
            ->postJson("/api/shares/{$share->id}/details", ['name' => '  Project v2 ', 'description' => 'Final cut'])
            ->assertOk()
            ->assertJsonPath('data.share.name', 'Project v2');

        $share->refresh();
        $this->assertSame('Project v2', $share->name);
        $this->assertSame('Final cut', $share->description);
        $this->get("/api/shares/{$share->long_id}")->assertOk()->assertJsonPath('data.share.name', 'Project v2');
    }

    public function test_a_field_left_out_stays_and_an_empty_one_clears(): void
    {
        $owner = $this->makeUser();
        $share = $this->makeShare($owner, ['a.txt' => 'a']);

        $this->actingAs($owner)->postJson("/api/shares/{$share->id}/details", ['description' => ''])->assertOk();

        $share->refresh();
        $this->assertSame('Project', $share->name);
        $this->assertNull($share->description);
    }

    public function test_details_keep_the_upload_limits(): void
    {
        $owner = $this->makeUser();
        $share = $this->makeShare($owner, ['a.txt' => 'a']);

        $this->actingAs($owner)->postJson("/api/shares/{$share->id}/details", ['name' => str_repeat('x', 256)])->assertStatus(422);
        $this->actingAs($owner)->postJson("/api/shares/{$share->id}/details", ['description' => str_repeat('x', 501)])->assertStatus(422);
        $this->assertSame('Project', $share->fresh()->name);
    }

    public function test_only_the_owner_or_an_admin_may_edit(): void
    {
        $owner = $this->makeUser();
        $share = $this->makeShare($owner, ['a.txt' => 'a']);

        $this->actingAs($this->makeUser())
            ->postJson("/api/shares/{$share->id}/details", ['name' => 'Taken over'])
            ->assertStatus(401);
        $this->actingAs($this->makeUser())
            ->postJson("/api/shares/{$share->id}/files/{$share->files[0]->id}/rename", ['name' => 'b.txt'])
            ->assertStatus(401);
        $this->assertSame('Project', $share->fresh()->name);

        $this->actingAs($this->makeUser(admin: true))
            ->postJson("/api/shares/{$share->id}/details", ['name' => 'Renamed by admin'])
            ->assertOk();
        $this->assertSame('Renamed by admin', $share->fresh()->name);
    }

    public function test_a_deleted_share_cannot_be_edited(): void
    {
        $owner = $this->makeUser();
        $share = $this->makeShare($owner, ['a.txt' => 'a']);
        $share->update(['status' => 'deleted']);

        $this->actingAs($owner)->postJson("/api/shares/{$share->id}/details", ['name' => 'x'])->assertStatus(422);
    }

    // ── files ───────────────────────────────────────────────────────────────

    public function test_renaming_a_file_changes_its_shown_name_and_downloads(): void
    {
        $owner = $this->makeUser();
        $share = $this->makeShare($owner, ['cut.mov' => 'video', 'notes.txt' => 'notes']);
        $file = $this->file($share, 'cut.mov');

        $this->actingAs($owner)
            ->postJson("/api/shares/{$share->id}/files/{$file->id}/rename", ['name' => 'Client cut v2.mov'])
            ->assertOk()
            ->assertJsonPath('data.file.name', 'Client cut v2.mov');

        $file->refresh();
        $this->assertSame('Client cut v2.mov', $file->original_name);
        // The file stays where it is on disk, so running downloads keep working.
        $this->assertSame('cut.mov', $file->name);
        $this->assertFileExists($share->folderPath() . '/cut.mov');

        $this->get("/api/shares/{$share->long_id}/download/file/Client cut v2.mov")->assertOk();
        $zip = $this->get("/api/shares/{$share->long_id}/download")->streamedContent();
        $this->assertStringContainsString('Client cut v2.mov', $zip);
    }

    /** A finished upload waiting to be added to a share, as add-files expects it. */
    private function upload(User $user, string $name, string $content): string
    {
        $uploadId = Str::random(16);
        @mkdir(storage_path('app/uploads'), 0777, true);
        file_put_contents(storage_path('app/uploads/' . $uploadId), $content);
        $file = File::create([
            'name' => \App\Utils\FileHelper::sanitizeFilename($name),
            'original_name' => $name,
            'size' => strlen($content),
            'type' => 'text/plain',
            'temp_path' => 'uploads/' . $uploadId,
            'storage_id' => (string) Str::uuid(),
        ]);
        \App\Models\UploadSession::create([
            'upload_id' => $uploadId,
            'user_id' => $user->id,
            'filename' => $name,
            'filesize' => strlen($content),
            'filetype' => 'text/plain',
            'total_chunks' => 1,
            'chunks_received' => 1,
            'status' => 'complete',
            'file_id' => $file->id,
        ]);

        return $uploadId;
    }

    private function addFiles(User $owner, Share $share, array $uploads): void
    {
        $this->actingAs($owner)
            ->postJson("/api/shares/{$share->id}/add-files", ['uploadIds' => array_keys($uploads), 'filePaths' => $uploads])
            ->assertOk();
    }

    public function test_a_file_added_under_the_old_name_does_not_replace_the_renamed_one(): void
    {
        $owner = $this->makeUser();
        $share = $this->makeShare($owner, ['a.txt' => 'first']);
        $file = $this->file($share, 'a.txt');
        $this->actingAs($owner)->postJson("/api/shares/{$share->id}/files/{$file->id}/rename", ['name' => 'b.txt'])->assertOk();

        $id = $this->upload($owner, 'a.txt', 'second');
        $this->addFiles($owner, $share, [$id => 'a.txt']);

        $share->refresh();
        $this->assertSame('first', file_get_contents($share->folderPath() . '/' . $this->file($share, 'b.txt')->name));
        $this->assertSame('second', file_get_contents($share->folderPath() . '/' . $this->file($share, 'a.txt')->name));
    }

    public function test_a_file_added_under_a_renamed_files_new_name_replaces_it(): void
    {
        $owner = $this->makeUser();
        $share = $this->makeShare($owner, ['a.txt' => 'first', 'keep.txt' => 'keep']);
        $file = $this->file($share, 'a.txt');
        $this->actingAs($owner)->postJson("/api/shares/{$share->id}/files/{$file->id}/rename", ['name' => 'b.txt'])->assertOk();

        $id = $this->upload($owner, 'b.txt', 'newer');
        $this->addFiles($owner, $share, [$id => 'b.txt']);

        $share->refresh();
        $this->assertCount(2, $share->files);
        $this->assertSame('newer', file_get_contents($share->folderPath() . '/' . $this->file($share, 'b.txt')->name));
        $this->assertFileDoesNotExist($share->folderPath() . '/a.txt');
    }

    public function test_names_that_clean_up_the_same_on_disk_both_stay(): void
    {
        $owner = $this->makeUser();
        $share = $this->makeShare($owner, ['keep.txt' => 'keep']);

        // Both become "Bericht _.pdf" on disk.
        $this->addFiles($owner, $share, [$this->upload($owner, 'Bericht ä.pdf', 'one') => 'Bericht ä.pdf']);
        $this->addFiles($owner, $share, [$this->upload($owner, 'Bericht ö.pdf', 'two') => 'Bericht ö.pdf']);

        $share->refresh();
        $this->assertSame('one', file_get_contents($share->folderPath() . '/' . $this->file($share, 'Bericht ä.pdf')->name));
        $this->assertSame('two', file_get_contents($share->folderPath() . '/' . $this->file($share, 'Bericht ö.pdf')->name));
    }

    public function test_a_name_already_in_the_folder_is_refused_but_another_folder_is_fine(): void
    {
        $owner = $this->makeUser();
        $share = $this->makeShare($owner, ['a.txt' => 'a', 'b.txt' => 'b', 'sub/c.txt' => 'c']);
        $file = $this->file($share, 'a.txt');

        $this->actingAs($owner)
            ->postJson("/api/shares/{$share->id}/files/{$file->id}/rename", ['name' => 'B.TXT'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'NAME_TAKEN');
        $this->assertSame('a.txt', $file->fresh()->display_name);

        $this->actingAs($owner)
            ->postJson("/api/shares/{$share->id}/files/{$file->id}/rename", ['name' => 'c.txt'])
            ->assertOk();
    }

    public function test_names_that_are_not_one_plain_file_name_are_refused(): void
    {
        $owner = $this->makeUser();
        $share = $this->makeShare($owner, ['a.txt' => 'a']);
        $file = $this->file($share, 'a.txt');

        foreach (['', '   ', '.', '..', '../evil.txt', 'sub/b.txt', 'b\\c.txt', "invoice\u{202E}fdp.exe", "tab\tname", str_repeat('x', 256)] as $bad) {
            $this->actingAs($owner)
                ->postJson("/api/shares/{$share->id}/files/{$file->id}/rename", ['name' => $bad])
                ->assertStatus(422)
                ->assertJsonPath('code', 'INVALID_NAME');
        }
        $this->assertSame('a.txt', $file->fresh()->display_name);
    }

    public function test_a_file_cannot_take_the_name_of_a_folder_beside_it(): void
    {
        $owner = $this->makeUser();
        $share = $this->makeShare($owner, ['a.txt' => 'a', 'Raw/clip.mov' => 'c']);

        $this->actingAs($owner)
            ->postJson("/api/shares/{$share->id}/files/{$this->file($share, 'a.txt')->id}/rename", ['name' => 'raw'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'NAME_TAKEN');
    }

    public function test_a_share_still_in_an_old_zip_cannot_rename_files(): void
    {
        $owner = $this->makeUser();
        $share = $this->makeShare($owner, ['a.txt' => 'a', 'b.txt' => 'b'], zipOnly: true);
        $file = $this->file($share, 'a.txt');

        $this->actingAs($owner)
            ->postJson("/api/shares/{$share->id}/files/{$file->id}/rename", ['name' => 'c.txt'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'SHARE_STILL_ZIPPED');
    }

    public function test_a_file_of_another_share_is_not_found(): void
    {
        $owner = $this->makeUser();
        $share = $this->makeShare($owner, ['a.txt' => 'a']);
        $foreign = $this->makeShare($this->makeUser(), ['x.txt' => 'x']);

        $this->actingAs($owner)
            ->postJson("/api/shares/{$share->id}/files/{$foreign->files[0]->id}/rename", ['name' => 'mine.txt'])
            ->assertStatus(404);
        $this->assertSame('x.txt', $foreign->files[0]->fresh()->name);
    }

    // ── app API ─────────────────────────────────────────────────────────────

    public function test_the_app_api_edits_details_and_renames_files(): void
    {
        $owner = $this->makeUser();
        $share = $this->makeShare($owner, ['a.txt' => 'a']);
        $file = $this->file($share, 'a.txt');

        $this->getJson('/api/app/v1/config')->assertJsonPath('data.features.share_editing', true);

        $this->postJson("/api/app/v1/shares/{$share->id}/details", ['name' => 'From the app'], $this->bearer($owner))
            ->assertOk()
            ->assertJsonPath('data.share.name', 'From the app');

        $this->postJson("/api/app/v1/shares/{$share->id}/files/{$file->id}/rename", ['name' => 'renamed.txt'], $this->bearer($owner))
            ->assertOk()
            ->assertJsonPath('data.share.files.0.name', 'renamed.txt');

        $this->postJson("/api/app/v1/shares/{$share->id}/files/{$file->id}/rename", ['name' => 'x/y'], $this->bearer($owner))
            ->assertStatus(422)
            ->assertJsonPath('code', 'INVALID_NAME');

        $this->postJson("/api/app/v1/shares/{$share->id}/details", ['name' => 'Taken over'], $this->bearer($this->makeUser()))
            ->assertStatus(403)
            ->assertJsonPath('code', 'AUTH_FORBIDDEN');
    }
}
