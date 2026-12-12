<?php

namespace Tests\Feature;

use App\Jobs\RecalculatePhysicalStorage;
use App\Models\Share;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

class UserShareStatsTest extends TestCase
{
    use RefreshDatabase;

    private function share(User $owner, array $attributes = []): Share
    {
        $id = Str::random(12);

        return Share::create(array_merge([
            'user_id' => $owner->id,
            'path' => $owner->id . '/' . $id,
            'long_id' => $id,
            'status' => 'ready',
            'expires_at' => now()->addDay(),
            'size' => 512,
            'file_count' => 1,
            'download_count' => 2,
        ], $attributes));
    }

    private function stats(User $admin)
    {
        return collect($this->actingAs($admin, 'sanctum')
            ->getJson('/api/users?include_share_stats=1')
            ->assertOk()
            ->json('data.users'))->pluck('share_stats', 'id');
    }

    public function test_account_totals_include_retained_files_and_only_count_available_shares_as_active(): void
    {
        $admin = User::factory()->create(['admin' => true]);
        $owner = User::factory()->create();
        $another = User::factory()->create();

        $this->share($owner);
        $this->share($owner, ['expires_at' => null, 'file_count' => 3]);
        $this->share($owner, ['expires_at' => now()->subDay()]);
        $this->share($owner, ['download_limit' => 2]);
        $this->share($owner, ['status' => 'pending_deletion']);
        $this->share($owner, ['status' => 'deleted']);
        $this->share($another, ['size' => 100]);

        $stats = $this->stats($admin);
        $this->assertSame([
            'count' => 5, 'active' => 2, 'files' => 7, 'downloads' => 10,
            'file_bytes' => 2560, 'disk_bytes' => null,
        ], $stats[$owner->id]);
        $this->assertSame(100, $stats[$another->id]['file_bytes']);
        $this->assertSame(0, $stats[$admin->id]['count']);
        $this->assertSame(0, $stats[$admin->id]['file_bytes']);

        // The All Shares picker has no need to request usage figures.
        $this->getJson('/api/users')->assertOk()->assertJsonMissingPath('data.users.0.share_stats');
    }

    public function test_disk_usage_counts_clones_once_per_owner_and_falls_back_after_an_upload(): void
    {
        $admin = User::factory()->create(['admin' => true]);
        $other = User::factory()->create();
        $original = $this->share($admin);
        $clone = $this->share($admin);
        $anotherOwner = $this->share($other);
        $root = sys_get_temp_dir() . '/erugo-stats-' . Str::uuid();
        $this->app->useStoragePath($root);

        try {
            foreach ([$original, $clone, $anotherOwner] as $share) {
                File::ensureDirectoryExists($share->folderPath());
            }
            $path = $original->folderPath() . '/file';
            file_put_contents($path, str_repeat('a', 512));
            link($path, $clone->folderPath() . '/file');
            link($path, $anotherOwner->folderPath() . '/file');
            File::ensureDirectoryExists(storage_path('app/shares/thumbs'));
            file_put_contents(storage_path('app/shares/thumbs/preview'), 'preview');

            (new RecalculatePhysicalStorage())->handle();
            $stats = $this->stats($admin);
            $this->assertSame(1024, $stats[$admin->id]['file_bytes']);
            $this->assertSame(512, $stats[$admin->id]['disk_bytes']);
            $this->assertSame(512, $stats[$other->id]['disk_bytes']);

            $this->share($admin);
            $stats = $this->stats($admin);
            $this->assertNull($stats[$admin->id]['disk_bytes']);
            $this->assertSame(1536, $stats[$admin->id]['file_bytes']);
        } finally {
            File::deleteDirectory($root);
        }
    }
}
