<?php

namespace Tests\Feature;

use App\Models\Download;
use App\Models\File;
use App\Models\Share;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * Each download keeps when it happened, from where and which files it took,
 * and the people who manage the share can read that back.
 */
class ShareDownloadLogTest extends TestCase
{
    use RefreshDatabase;

    private array $dirs = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        foreach ($this->dirs as $dir) {
            $this->removeTree($dir);
        }
        parent::tearDown();
    }

    private function removeTree(string $dir): void
    {
        if (is_file($dir)) {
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

    private function user(bool $admin = false): User
    {
        return User::createAccount([
            'name' => 'User',
            'email' => 'u' . Str::random(6) . '@example.com',
            'password' => 'password',
        ], ['active' => true, 'admin' => $admin]);
    }

    private function headers(User $user): array
    {
        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user)];
    }

    /** A public share with three files, one of them in a folder. */
    private function share(User $owner): Share
    {
        $longId = 'log-' . Str::random(8);
        $path = $owner->id . '/' . $longId;
        $dir = storage_path('app/shares/' . $path);
        $this->dirs[] = $dir;
        mkdir($dir . '/docs', 0755, true);

        $share = Share::create([
            'user_id' => $owner->id,
            'name' => 'Logged',
            'path' => $path,
            'long_id' => $longId,
            'size' => 9,
            'file_count' => 3,
            'expires_at' => now()->addDays(7),
            'status' => 'ready',
        ]);
        foreach (['a.txt' => null, 'b.txt' => null, 'c.txt' => 'docs'] as $name => $folder) {
            file_put_contents($dir . '/' . ($folder ? $folder . '/' : '') . $name, 'abc');
            File::create([
                'name' => $name,
                'original_name' => 'Original ' . $name,
                'size' => 3,
                'type' => 'text/plain',
                'share_id' => $share->id,
                'full_path' => $folder,
                'storage_id' => (string) Str::uuid(),
            ]);
        }

        return $share->fresh(['files']);
    }

    public function test_a_download_of_the_whole_share_keeps_no_names(): void
    {
        $share = $this->share($this->user());

        $this->get("/api/shares/{$share->long_id}/download")->assertOk();

        $download = Download::where('share_id', $share->id)->sole();
        $this->assertSame(3, $download->file_count);
        $this->assertNull($download->files);
    }

    public function test_a_download_of_some_files_keeps_their_names(): void
    {
        $share = $this->share($this->user());
        $ids = $share->files->whereIn('name', ['a.txt', 'c.txt'])->pluck('id')->implode(',');

        $this->get("/api/shares/{$share->long_id}/download?files={$ids}")->assertOk();

        $download = Download::where('share_id', $share->id)->sole();
        $this->assertSame(2, $download->file_count);
        $this->assertEqualsCanonicalizing(['Original a.txt', 'docs/Original c.txt'], $download->files);
    }

    public function test_a_single_file_download_keeps_its_name(): void
    {
        $share = $this->share($this->user());

        $this->get("/api/shares/{$share->long_id}/download/file/Original%20b.txt")->assertOk();

        $download = Download::where('share_id', $share->id)->sole();
        $this->assertSame(1, $download->file_count);
        $this->assertSame(['Original b.txt'], $download->files);
    }

    /** One reader per test: the guard keeps the first request's user for the rest of a test. */
    private function readLog(bool $asAdmin): void
    {
        $owner = $this->user();
        $share = $this->share($owner);
        $this->get("/api/shares/{$share->long_id}/download")->assertOk();
        $this->get("/api/shares/{$share->long_id}/download/file/Original%20a.txt")->assertOk();

        $reader = $asAdmin ? $this->user(true) : $owner;
        $response = $this->getJson("/api/shares/{$share->id}/downloads", $this->headers($reader))
            ->assertOk()
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.ip_visible', $asAdmin)
            ->assertJsonCount(2, 'data.downloads');
        $first = $response->json('data.downloads.0');
        $this->assertSame(['Original a.txt'], $first['files']);
        $this->assertArrayHasKey('created_at', $first);
        $this->assertArrayHasKey('user_agent', $first);
        // The IP address is for admins only.
        $this->assertSame($asAdmin, array_key_exists('ip_address', $first));
    }

    public function test_the_owner_reads_the_log_without_the_ip_address(): void
    {
        $this->readLog(false);
    }

    public function test_an_admin_reads_the_log_with_the_ip_address(): void
    {
        $this->readLog(true);
    }

    public function test_other_people_cannot_read_the_log(): void
    {
        $share = $this->share($this->user());
        $this->get("/api/shares/{$share->long_id}/download")->assertOk();

        $this->getJson("/api/shares/{$share->id}/downloads")->assertStatus(401);
        $this->getJson("/api/shares/{$share->id}/downloads", $this->headers($this->user()))->assertStatus(401);
        $this->getJson('/api/shares/999999/downloads', $this->headers($this->user(true)))->assertStatus(404);
    }

    public function test_the_log_shows_the_newest_200_and_the_total(): void
    {
        $owner = $this->user();
        $share = $this->share($owner);
        for ($i = 0; $i < 205; $i++) {
            Download::create(['share_id' => $share->id, 'ip_address' => '10.0.0.1', 'user_agent' => 'test']);
        }

        $this->getJson("/api/shares/{$share->id}/downloads", $this->headers($owner))
            ->assertOk()
            ->assertJsonPath('data.total', 205)
            ->assertJsonCount(200, 'data.downloads');
    }

    public function test_only_the_first_names_are_kept_but_the_count_is_exact(): void
    {
        $owner = $this->user();
        $share = $this->share($owner);
        $files = collect(range(1, Download::MAX_FILE_NAMES + 5))
            ->map(fn ($i) => new File(['name' => "f{$i}.txt", 'original_name' => "f{$i}.txt"]));
        $share->setRelation('files', $files->push(new File(['name' => 'extra.txt']))->values());

        $download = Download::create(['share_id' => $share->id, 'ip_address' => '10.0.0.1', 'user_agent' => 'test']);
        $download->recordFiles($share, $files->take(Download::MAX_FILE_NAMES + 5)->values());

        $download = $download->fresh();
        $this->assertSame(Download::MAX_FILE_NAMES + 5, $download->file_count);
        $this->assertCount(Download::MAX_FILE_NAMES, $download->files);
    }

    public function test_downloads_from_before_keep_working(): void
    {
        $owner = $this->user();
        $share = $this->share($owner);
        Download::create(['share_id' => $share->id, 'ip_address' => '10.0.0.1', 'user_agent' => 'old']);

        $this->getJson("/api/shares/{$share->id}/downloads", $this->headers($owner))
            ->assertOk()
            ->assertJsonPath('data.downloads.0.file_count', null)
            ->assertJsonPath('data.downloads.0.files', null);
    }
}
