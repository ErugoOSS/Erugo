<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\Share;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Tests\TestCase;
use ZipArchive;

/**
 * The diagnostics bundle is made to be sent to someone else, so it must not
 * carry names, emails, share names or credentials, and it has to open with
 * the password it came with.
 */
class DiagnosticsBundleTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/stats/diagnostics';

    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();

        // A storage folder of its own, so the log files written here don't
        // mix with the checkout's
        $this->storage = sys_get_temp_dir() . '/erugo-diag-test-' . uniqid();
        File::makeDirectory($this->storage . '/logs', 0755, true);
        File::makeDirectory($this->storage . '/app/shares', 0755, true);
        $this->app->useStoragePath($this->storage);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    private function admin(): User
    {
        return User::factory()->create([
            'admin' => true,
            'name' => 'Alice Adminsdottir',
            'email' => 'alice.admin@example.org',
        ]);
    }

    /**
     * @return array<string, string> file name => contents
     */
    private function openBundle(array $data): array
    {
        $path = tempnam(sys_get_temp_dir(), 'diag-zip-');
        file_put_contents($path, base64_decode($data['zip']));

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path) === true, 'The bundle is not a readable zip');

        // Without the password nothing comes out
        $this->assertFalse($zip->getFromIndex(0), 'The bundle opened without a password');

        $zip->setPassword($data['key']);
        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $this->assertSame(ZipArchive::EM_AES_256, $stat['encryption_method'], $stat['name'] . ' is not AES-256');
            $files[$stat['name']] = $zip->getFromIndex($i);
        }
        $zip->close();
        unlink($path);

        return $files;
    }

    public function test_guests_cannot_make_a_bundle(): void
    {
        $this->postJson(self::URL)->assertUnauthorized();
    }

    public function test_non_admins_cannot_make_a_bundle(): void
    {
        $user = User::factory()->create(['admin' => false]);

        $this->actingAs($user, 'sanctum')->postJson(self::URL)->assertForbidden();
    }

    public function test_bundle_opens_with_its_password_and_holds_the_expected_files(): void
    {
        $response = $this->actingAs($this->admin(), 'sanctum')->postJson(self::URL)->assertOk();

        $data = $response->json('data');
        $this->assertMatchesRegularExpression('/^erugo-diagnostics-\d{4}-\d{2}-\d{2}-\d{6}\.zip$/', $data['filename']);
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{6}-[a-z0-9]{6}-[A-Z0-9]{6}$/', $data['key']);

        $files = $this->openBundle($data);

        $this->assertEqualsCanonicalizing([
            'README.txt',
            'system.json',
            'environment.json',
            'settings.json',
            'counts.json',
            'storage.json',
            'queue.json',
            'logs/erugo.log',
        ], array_keys($files));

        foreach ($files as $name => $contents) {
            if (str_ends_with($name, '.json')) {
                $this->assertIsArray(json_decode($contents, true), "{$name} is not valid JSON");
            }
        }

        $counts = json_decode($files['counts.json'], true);
        $this->assertSame(1, $counts['users']['total']);
        $this->assertSame(1, $counts['users']['admins']);
    }

    public function test_bundle_leaves_out_people_shares_and_credentials(): void
    {
        $admin = $this->admin();
        $user = User::factory()->create(['name' => 'Bob Uploader', 'email' => 'bob.uploader@example.net']);

        Share::create([
            'user_id' => $user->id,
            'name' => 'Quarterly Board Pack',
            'description' => '',
            'path' => 'test/' . $user->id . '/' . uniqid(),
            'long_id' => 'share-' . uniqid(),
            'size' => 0,
            'file_count' => 0,
            'download_limit' => null,
            'download_count' => 0,
            'require_email' => false,
            'expires_at' => Carbon::now()->addDays(30),
            'status' => 'ready',
        ]);

        Setting::where('key', 'smtp_password')->update(['value' => 'smtp-password-do-not-leak']);
        Setting::where('key', 'smtp_username')->update(['value' => 'mailer-account-name']);
        Setting::where('key', 'smtp_port')->update(['value' => '2525']);

        $files = $this->openBundle(
            $this->actingAs($admin, 'sanctum')->postJson(self::URL)->assertOk()->json('data')
        );
        $all = implode("\n", $files);

        foreach ([
            'Alice Adminsdottir', 'alice.admin@example.org',
            'Bob Uploader', 'bob.uploader@example.net',
            'Quarterly Board Pack',
            'smtp-password-do-not-leak', 'mailer-account-name',
            'testing-jwt-secret-key-for-phpunit-only',
        ] as $secret) {
            $this->assertStringNotContainsString($secret, $all);
        }

        $settings = json_decode($files['settings.json'], true)['settings'];
        $this->assertSame('[withheld, set]', $settings['smtp_password']);
        $this->assertSame('[withheld, set]', $settings['smtp_username']);
        // Settings known to be safe come through as they are
        $this->assertSame('2525', $settings['smtp_port']);

        $env = json_decode($files['environment.json'], true)['environment'];
        $this->assertArrayNotHasKey('APP_KEY', $env);
        $this->assertArrayNotHasKey('JWT_SECRET', $env);
        $this->assertSame('sqlite', $env['DB_CONNECTION']);
    }

    public function test_bundle_includes_the_newest_logs_with_emails_and_tokens_scrubbed(): void
    {
        $logs = $this->storage . '/logs';
        file_put_contents($logs . '/erugo-2026-01-01.log', "old line\n");
        touch($logs . '/erugo-2026-01-01.log', time() - 86400);
        file_put_contents($logs . '/erugo-2026-01-02.log', implode("\n", [
            '[2026-01-02 10:00:00] production.ERROR: Mail to carol@example.com failed',
            '[2026-01-02 10:00:01] production.INFO: Authorization: Bearer abc123secret',
            '[2026-01-02 10:00:02] production.INFO: token eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOjF9.c2lnbmF0dXJl',
            '[2026-01-02 10:00:03] production.INFO: newest line',
        ]) . "\n");

        $files = $this->openBundle(
            $this->actingAs($this->admin(), 'sanctum')->postJson(self::URL)->assertOk()->json('data')
        );
        $log = $files['logs/erugo.log'];

        $this->assertStringContainsString('newest line', $log);
        $this->assertStringContainsString('old line', $log);
        // Oldest first, newest at the bottom
        $this->assertLessThan(strpos($log, 'newest line'), strpos($log, 'old line'));

        $this->assertStringContainsString('Mail to [email] failed', $log);
        $this->assertStringContainsString('Bearer [token]', $log);
        $this->assertStringNotContainsString('carol@example.com', $log);
        $this->assertStringNotContainsString('abc123secret', $log);
        $this->assertStringNotContainsString('eyJhbGciOiJIUzI1NiJ9', $log);
    }

    public function test_bundle_logs_never_hold_the_smtp_password(): void
    {
        Setting::where('key', 'smtp_password')->update(['value' => 'Sm7p-Pa55word']);
        file_put_contents($this->storage . '/logs/erugo-2026-01-02.log',
            "[2026-01-02 10:00:00] production.ERROR: Failed to authenticate with password \"Sm7p-Pa55word\"\n");

        $files = $this->openBundle(
            $this->actingAs($this->admin(), 'sanctum')->postJson(self::URL)->assertOk()->json('data')
        );

        $this->assertStringNotContainsString('Sm7p-Pa55word', $files['logs/erugo.log']);
        $this->assertStringContainsString('password "[secret]"', $files['logs/erugo.log']);
    }

    public function test_bundles_are_rate_limited(): void
    {
        $admin = $this->admin();

        for ($i = 0; $i < 3; $i++) {
            $this->actingAs($admin, 'sanctum')->postJson(self::URL)->assertOk();
        }

        $this->actingAs($admin, 'sanctum')->postJson(self::URL)->assertStatus(429);
    }
}
