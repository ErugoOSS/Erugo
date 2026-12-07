<?php

namespace Tests\Feature;

use App\Models\File;
use App\Models\Setting;
use App\Models\Share;
use App\Models\User;
use App\Services\SettingsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The share lists used to run extra queries for every share they returned.
 * These make sure a longer list costs no more queries than a short one.
 */
class ShareListQueriesTest extends TestCase
{
    use RefreshDatabase;

    private function makeShares(User $owner, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $share = Share::create([
                'user_id'        => $owner->id,
                'name'           => 'Share ' . $i,
                'description'    => '',
                'path'           => 'path-' . uniqid(),
                'long_id'        => 'share-' . uniqid(),
                'size'           => 1024,
                'file_count'     => 2,
                'download_limit' => null,
                'download_count' => 0,
                'require_email'  => false,
                'expires_at'     => Carbon::now()->addDays(7),
                'status'         => 'active',
            ]);

            foreach (['a.txt', 'b.txt'] as $name) {
                File::create([
                    'name'          => $name,
                    'original_name' => $name,
                    'size'          => 512,
                    'type'          => 'text/plain',
                    'share_id'      => $share->id,
                ]);
            }
        }
    }

    private function queriesFor(User $user, string $url): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $this->actingAs($user, 'sanctum')->getJson($url);

        DB::disableQueryLog();
        $response->assertOk();

        return count(DB::getQueryLog());
    }

    public function test_my_shares_runs_the_same_queries_however_many_shares_there_are(): void
    {
        $owner = User::factory()->create();

        $this->makeShares($owner, 2);
        $few = $this->queriesFor($owner, '/api/shares?show_deleted=false');

        $this->makeShares($owner, 18);
        $many = $this->queriesFor($owner, '/api/shares?show_deleted=false');

        // The first request also loads the settings into the cache, so the
        // second can come in lower, but never higher.
        $this->assertLessThanOrEqual($few, $many);
    }

    public function test_all_shares_runs_the_same_queries_however_many_shares_there_are(): void
    {
        $admin = User::factory()->create(['admin' => true]);
        $owner = User::factory()->create();

        $this->makeShares($owner, 2);
        $few = $this->queriesFor($admin, '/api/shares/all?show_deleted=true');

        $this->makeShares($owner, 18);
        $many = $this->queriesFor($admin, '/api/shares/all?show_deleted=true');

        // The first request also loads the settings into the cache, so the
        // second can come in lower, but never higher.
        $this->assertLessThanOrEqual($few, $many);
    }

    public function test_listed_shares_still_report_file_count_and_cleanup_date(): void
    {
        $owner = User::factory()->create();
        Setting::updateOrCreate(
            ['key' => 'clean_files_after_days'],
            ['value' => '10', 'group' => 'system.shares']
        );
        $this->makeShares($owner, 1);

        $share = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/shares?show_deleted=false')
            ->assertOk()
            ->json('data.shares.0');

        $this->assertSame(2, $share['file_count']);
        $this->assertTrue(
            Carbon::parse($share['deletes_at'])->equalTo(Carbon::parse($share['expires_at'])->addDays(10))
        );
    }

    public function test_saving_a_setting_through_the_model_is_seen_straight_away(): void
    {
        $settings = app(SettingsService::class);

        Setting::updateOrCreate(
            ['key' => 'clean_files_after_days'],
            ['value' => '10', 'group' => 'system.shares']
        );
        $this->assertSame(10, $settings->get('clean_files_after_days'));

        Setting::where('key', 'clean_files_after_days')->first()->update(['value' => '45']);
        $this->assertSame(45, $settings->get('clean_files_after_days'));

        Setting::where('key', 'clean_files_after_days')->first()->delete();
        $this->assertNull($settings->get('clean_files_after_days'));
    }
}
