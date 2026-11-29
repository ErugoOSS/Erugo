<?php

namespace Tests\Feature;

use App\Models\File;
use App\Models\Share;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * A password-protected share must not give away its name, files, message or
 * sender until the right password is sent. Single files inside it must be
 * downloadable with the password sent by POST.
 */
class PasswordShareAccessTest extends TestCase
{
    use RefreshDatabase;

    private string $sharePath;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
        // Downloads record a download and may email the owner.
        Queue::fake();
    }

    protected function tearDown(): void
    {
        if (isset($this->sharePath) && is_dir($this->sharePath)) {
            array_map('unlink', glob($this->sharePath . '/*'));
            rmdir($this->sharePath);
        }
        parent::tearDown();
    }

    private function makeShare(?string $password): Share
    {
        $owner = User::createAccount([
            'name' => 'Alice Sender',
            'email' => 'alice' . uniqid() . '@example.com',
            'password' => 'password',
        ], ['active' => true]);

        $path = 'test/' . $owner->id . '/' . uniqid();
        $this->sharePath = storage_path('app/shares/' . $path);
        mkdir($this->sharePath, 0750, true);
        file_put_contents($this->sharePath . '/secret-plans.txt', 'the contents');

        $share = Share::create([
            'user_id' => $owner->id,
            'name' => 'Q3 layoffs',
            'description' => 'Do not forward',
            'path' => $path,
            'long_id' => 'share-' . uniqid(),
            'size' => 12,
            'file_count' => 1,
            'download_limit' => null,
            'download_count' => 0,
            'require_email' => false,
            'expires_at' => Carbon::now()->addDays(7),
            'status' => 'ready',
            'password' => $password ? Hash::make($password) : null,
        ]);

        File::create([
            'name' => 'secret-plans.txt',
            'original_name' => 'secret-plans.txt',
            'size' => 12,
            'type' => 'text/plain',
            'share_id' => $share->id,
            'full_path' => '',
        ]);

        return $share;
    }

    public function test_open_share_shows_its_details(): void
    {
        $share = $this->makeShare(null);

        $this->getJson("/api/shares/{$share->long_id}")
            ->assertOk()
            ->assertJsonPath('data.share.name', 'Q3 layoffs')
            ->assertJsonPath('data.share.files.0.name', 'secret-plans.txt');
    }

    public function test_protected_share_without_password_shows_nothing_about_its_contents(): void
    {
        $share = $this->makeShare('hunter2');

        $response = $this->getJson("/api/shares/{$share->long_id}")
            ->assertOk()
            ->assertJsonPath('data.share.locked', true)
            ->assertJsonPath('data.share.password_protected', true);

        $body = $response->getContent();
        foreach (['Q3 layoffs', 'Do not forward', 'secret-plans', 'Alice'] as $leak) {
            $this->assertStringNotContainsString($leak, $body);
        }
        $this->assertArrayNotHasKey('files', $response->json('data.share'));
    }

    public function test_protected_share_with_wrong_password_is_refused(): void
    {
        $share = $this->makeShare('hunter2');

        $response = $this->getJson("/api/shares/{$share->long_id}", ['X-Share-Password' => 'wrong'])
            ->assertStatus(401)
            ->assertJsonPath('message', 'Invalid password');

        $this->assertStringNotContainsString('Q3 layoffs', $response->getContent());
    }

    public function test_protected_share_with_right_password_shows_its_details(): void
    {
        $share = $this->makeShare('hunter2');

        $this->getJson("/api/shares/{$share->long_id}", ['X-Share-Password' => 'hunter2'])
            ->assertOk()
            ->assertJsonPath('data.share.name', 'Q3 layoffs')
            ->assertJsonPath('data.share.description', 'Do not forward')
            ->assertJsonPath('data.share.files.0.name', 'secret-plans.txt')
            ->assertJsonMissingPath('data.share.locked');
    }

    public function test_single_file_from_protected_share_downloads_with_password_by_post(): void
    {
        $share = $this->makeShare('hunter2');

        $response = $this->post("/api/shares/{$share->long_id}/download/file/secret-plans.txt", [
            'password' => 'hunter2',
        ]);

        $response->assertOk();
        $this->assertSame(1, $share->fresh()->download_count);
    }

    public function test_single_file_from_protected_share_needs_the_password(): void
    {
        $share = $this->makeShare('hunter2');

        $this->post("/api/shares/{$share->long_id}/download/file/secret-plans.txt")
            ->assertStatus(401);
        $this->post("/api/shares/{$share->long_id}/download/file/secret-plans.txt", ['password' => 'wrong'])
            ->assertStatus(401);
    }
}
