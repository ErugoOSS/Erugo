<?php

namespace Tests\Feature;

use App\Models\File;
use App\Models\Setting;
use App\Models\UploadSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * Parallel uploads send a file as several partial uploads, then ask tusd to
 * join them into a final upload. These tests cover how the hooks treat each.
 */
class TusdParallelUploadTest extends TestCase
{
    use RefreshDatabase;

    private const HOOK_KEY = 'test-hook-key';

    private User $user;
    private array $createdPaths = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['services.tusd.hook_secret' => self::HOOK_KEY]);
        $this->user = User::factory()->create();
    }

    protected function tearDown(): void
    {
        foreach ($this->createdPaths as $path) {
            @unlink($path);
        }
        parent::tearDown();
    }

    private function hook(string $type, array $upload, ?User $as = null)
    {
        $token = JWTAuth::fromUser($as ?? $this->user);

        return $this->postJson('/api/tusd-hooks', [
            'Type' => $type,
            'Event' => [
                'Upload' => $upload,
                'HTTPRequest' => [
                    'Header' => ['Authorization' => ['Bearer ' . $token]],
                ],
            ],
        ], ['Hook-Secret' => self::HOOK_KEY]);
    }

    private function partial(string $id, int $size): array
    {
        return ['ID' => $id, 'Size' => $size, 'IsPartial' => true, 'IsFinal' => false, 'MetaData' => []];
    }

    private function final(string $id, int $size, array $partialIds): array
    {
        return [
            'ID' => $id,
            'Size' => $size,
            'IsPartial' => false,
            'IsFinal' => true,
            'PartialUploads' => $partialIds,
            'MetaData' => ['filename' => 'big.bin', 'filetype' => 'application/octet-stream'],
        ];
    }

    /** Put a file in the tusd upload folder, as tusd would. */
    private function fakeUploadOnDisk(string $id): string
    {
        $dir = storage_path('app/uploads');
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $path = $dir . '/' . $id;
        file_put_contents($path, 'data');
        file_put_contents($path . '.info', '{}');
        $this->createdPaths[] = $path;
        $this->createdPaths[] = $path . '.info';
        return $path;
    }

    private function setMaxShareSize(int $megabytes): void
    {
        Setting::updateOrCreate(['key' => 'max_share_size'], ['value' => (string) $megabytes, 'group' => 'system.shares']);
        Setting::updateOrCreate(['key' => 'max_share_size_unit'], ['value' => 'MB', 'group' => 'system.shares']);
        Cache::flush();
    }

    public function test_partial_upload_is_recorded_as_partial_and_never_becomes_a_file(): void
    {
        $this->hook('pre-create', $this->partial('aa01', 100))->assertOk();
        $this->hook('post-create', $this->partial('aa01', 100))->assertOk();
        $this->hook('post-finish', $this->partial('aa01', 100))->assertOk();

        $session = UploadSession::where('upload_id', 'aa01')->first();
        $this->assertSame('partial', $session->status);
        $this->assertNull($session->file_id);
        $this->assertSame(0, File::count());
    }

    public function test_final_upload_is_refused_when_a_partial_belongs_to_someone_else(): void
    {
        $other = User::factory()->create();
        $this->hook('post-create', $this->partial('bb01', 100))->assertOk();
        $this->hook('post-create', $this->partial('bb02', 100), $other)->assertOk();

        $this->hook('pre-create', $this->final('bb03', 200, ['bb01', 'bb02']))
            ->assertStatus(403);
    }

    public function test_final_upload_is_refused_when_a_partial_does_not_exist(): void
    {
        $this->hook('post-create', $this->partial('cc01', 100))->assertOk();

        $this->hook('pre-create', $this->final('cc03', 200, ['cc01', 'cc02']))
            ->assertStatus(403);
    }

    public function test_final_upload_size_does_not_count_its_partials_twice(): void
    {
        $this->setMaxShareSize(1);
        $part = 400 * 1024;

        $this->hook('pre-create', $this->partial('dd01', $part))->assertOk();
        $this->hook('post-create', $this->partial('dd01', $part))->assertOk();
        $this->hook('pre-create', $this->partial('dd02', $part))->assertOk();
        $this->hook('post-create', $this->partial('dd02', $part))->assertOk();

        // 800 KB fits in 1 MB. Counting the partials as well would make it 1.6 MB.
        $this->hook('pre-create', $this->final('dd03', 2 * $part, ['dd01', 'dd02']))
            ->assertOk()
            ->assertJsonPath('ok', true);
    }

    public function test_partials_still_count_towards_the_limit_for_other_uploads(): void
    {
        $this->setMaxShareSize(1);
        $part = 400 * 1024;

        $this->hook('post-create', $this->partial('ee01', $part))->assertOk();
        $this->hook('post-create', $this->partial('ee02', $part))->assertOk();

        // A separate 400 KB file on top of 800 KB of partials goes over 1 MB.
        $this->hook('pre-create', ['ID' => '', 'Size' => $part, 'MetaData' => []])
            ->assertStatus(413);
    }

    public function test_finished_final_upload_creates_the_file_and_removes_its_partials(): void
    {
        $part1 = $this->fakeUploadOnDisk('ff01');
        $part2 = $this->fakeUploadOnDisk('ff02');
        $this->fakeUploadOnDisk('ff03');

        $this->hook('post-create', $this->partial('ff01', 100))->assertOk();
        $this->hook('post-create', $this->partial('ff02', 100))->assertOk();
        $this->hook('pre-create', $this->final('ff03', 200, ['ff01', 'ff02']))->assertOk();
        $this->hook('post-create', $this->final('ff03', 200, ['ff01', 'ff02']))->assertOk();
        $this->hook('post-finish', $this->final('ff03', 200, ['ff01', 'ff02']))->assertOk();

        $session = UploadSession::where('upload_id', 'ff03')->first();
        $this->assertSame('complete', $session->status);
        $this->assertNotNull($session->file_id);
        $this->assertSame('big.bin', File::find($session->file_id)->original_name);

        $this->assertSame(0, UploadSession::whereIn('upload_id', ['ff01', 'ff02'])->count());
        $this->assertFileDoesNotExist($part1);
        $this->assertFileDoesNotExist($part1 . '.info');
        $this->assertFileDoesNotExist($part2);
        $this->assertFileExists(storage_path('app/uploads/ff03'));
    }

    public function test_finished_final_upload_leaves_other_users_partials_alone(): void
    {
        $other = User::factory()->create();
        $theirs = $this->fakeUploadOnDisk('ab02');

        $this->hook('post-create', $this->partial('ab01', 100))->assertOk();
        $this->hook('post-create', $this->partial('ab02', 100), $other)->assertOk();
        $this->hook('post-create', $this->final('ab03', 200, ['ab01', 'ab02']))->assertOk();
        $this->hook('post-finish', $this->final('ab03', 200, ['ab01', 'ab02']))->assertOk();

        $this->assertFileExists($theirs);
        $this->assertSame(1, UploadSession::where('upload_id', 'ab02')->count());
    }

    public function test_partial_upload_can_be_verified_for_resuming(): void
    {
        $this->fakeUploadOnDisk('ac01');
        $this->hook('post-create', $this->partial('ac01', 100))->assertOk();

        $this->withHeader('Authorization', 'Bearer ' . JWTAuth::fromUser($this->user))
            ->getJson('/api/uploads/verify/ac01')
            ->assertOk();
    }
}
