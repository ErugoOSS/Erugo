<?php

namespace Tests\Feature;

use App\Models\Share;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Share passwords and share links are checked on public routes, so guessing
 * them has to be slowed down.
 */
class ShareGuessingLimitTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'hunter2';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
        Queue::fake();
    }

    private function makeShare(): Share
    {
        $owner = User::createAccount([
            'name' => 'Owner',
            'email' => 'owner' . uniqid() . '@example.com',
            'password' => 'password',
        ], ['active' => true]);

        return Share::create([
            'user_id' => $owner->id,
            'name' => 'Private files',
            'path' => 'test/' . $owner->id . '/' . uniqid(),
            'long_id' => 'share-' . uniqid(),
            'size' => 1,
            'file_count' => 1,
            'download_count' => 0,
            'require_email' => false,
            'expires_at' => Carbon::now()->addDays(7),
            'status' => 'ready',
            'password' => Hash::make(self::PASSWORD),
        ]);
    }

    private function read(Share $share, string $password, string $api = 'web')
    {
        $url = $api === 'web' ? "/api/shares/{$share->long_id}" : "/api/app/v1/shares/{$share->long_id}";

        return $this->getJson($url, ['X-Share-Password' => $password]);
    }

    public function test_ten_wrong_passwords_lock_the_share_for_that_address(): void
    {
        $share = $this->makeShare();

        for ($i = 0; $i < 10; $i++) {
            $this->read($share, 'wrong-' . $i)->assertUnauthorized();
        }

        $this->read($share, 'wrong-again')->assertStatus(429)->assertHeader('Retry-After');
        // The right password doesn't get through while locked either, or the
        // lock would tell a guesser when they'd found it.
        $this->read($share, self::PASSWORD)->assertStatus(429);
    }

    public function test_the_app_api_counts_the_same_attempts(): void
    {
        $share = $this->makeShare();

        for ($i = 0; $i < 10; $i++) {
            $this->read($share, 'wrong-' . $i, 'web')->assertUnauthorized();
        }

        $this->read($share, 'wrong', 'app')->assertStatus(429)->assertJsonPath('code', 'SHARE_PASSWORD_LOCKED');
    }

    public function test_downloads_count_wrong_passwords_too(): void
    {
        $share = $this->makeShare();

        for ($i = 0; $i < 10; $i++) {
            $this->postJson("/api/app/v1/shares/{$share->long_id}/download", [], ['X-Share-Password' => 'wrong-' . $i])
                ->assertUnauthorized();
        }

        $this->postJson("/api/app/v1/shares/{$share->long_id}/download", [], ['X-Share-Password' => 'wrong'])
            ->assertStatus(429);
    }

    public function test_the_right_password_works_after_a_few_mistakes(): void
    {
        $share = $this->makeShare();

        for ($i = 0; $i < 3; $i++) {
            $this->read($share, 'wrong-' . $i)->assertUnauthorized();
        }

        $this->read($share, self::PASSWORD)->assertOk()->assertJsonPath('data.share.name', 'Private files');
    }

    public function test_guessing_across_many_shares_is_limited_too(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->read($this->makeShare(), 'wrong')->assertUnauthorized();
        }

        $this->read($this->makeShare(), 'wrong')->assertStatus(429);
    }

    public function test_share_lookups_are_rate_limited(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->getJson('/api/shares/no-such-share-' . $i);
        }

        $this->getJson('/api/shares/no-such-share-final')->assertStatus(429);
        $this->getJson('/api/app/v1/shares/no-such-share-final')->assertStatus(429);
    }
}
