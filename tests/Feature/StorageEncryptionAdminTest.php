<?php

namespace Tests\Feature;

use App\Jobs\RecalculatePhysicalStorage;
use App\Models\File;
use App\Models\Setting;
use App\Models\Share;
use App\Models\User;
use App\Services\SettingsService;
use App\Services\StorageEncryption;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File as Filesystem;
use Illuminate\Support\Str;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;
use ZipArchive;

/**
 * Turning encryption on and off: the setting, the key status admins see,
 * the diagnostics bundle, and the encrypt-existing-files and decrypt-files
 * commands.
 */
class StorageEncryptionAdminTest extends TestCase
{
    use RefreshDatabase;

    private string $storage;
    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();

        $this->key = base64_encode(random_bytes(32));
        config(['app.storage_encryption_key' => $this->key]);

        // A storage folder of its own, so the commands only see these files.
        $this->storage = sys_get_temp_dir() . '/erugo-enc-admin-' . uniqid();
        Filesystem::makeDirectory($this->storage . '/logs', 0755, true);
        Filesystem::makeDirectory($this->storage . '/app/shares/thumbs', 0755, true);
        $this->app->useStoragePath($this->storage);
    }

    protected function tearDown(): void
    {
        Filesystem::deleteDirectory($this->storage);
        parent::tearDown();
    }

    private function withoutKey(): void
    {
        config(['app.storage_encryption_key' => '']);
    }

    private function setEnabled(bool $on): void
    {
        Setting::where('key', StorageEncryption::SETTING_ENABLED)->update(['value' => $on ? 'true' : 'false']);
        app(SettingsService::class)->clearCache();
    }

    private function enabledSetting(): ?string
    {
        return Setting::where('key', StorageEncryption::SETTING_ENABLED)->value('value');
    }

    private function bearer(User $user): array
    {
        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user)];
    }

    private function admin(): User
    {
        return User::factory()->create(['admin' => true]);
    }

    private function saveEnabled(string $value)
    {
        return $this->putJson('/api/settings', ['settings' => [
            ['key' => StorageEncryption::SETTING_ENABLED, 'value' => $value],
        ]], $this->bearer($this->admin()));
    }

    // ── the setting ─────────────────────────────────────────────────────────

    public function test_encryption_cannot_be_turned_on_without_a_key(): void
    {
        $this->withoutKey();

        $this->saveEnabled('true')
            ->assertStatus(422)
            ->assertJsonPath('code', 'storage_key_missing');

        $this->assertSame('false', $this->enabledSetting());
    }

    public function test_encryption_can_be_turned_on_with_a_key_and_off_without_one(): void
    {
        $this->saveEnabled('true')->assertOk();
        $this->assertSame('true', $this->enabledSetting());
        $this->assertTrue(app(StorageEncryption::class)->isEnabled());

        $this->withoutKey();
        // Saving the other settings again with the setting still on works,
        // so a lost key doesn't lock the settings page.
        $this->saveEnabled('true')->assertOk();
        $this->saveEnabled('false')->assertOk();
        $this->assertSame('false', $this->enabledSetting());
    }

    public function test_admins_see_whether_a_key_is_set_but_never_the_key(): void
    {
        $response = $this->getJson('/api/settings/storage-encryption-status', $this->bearer($this->admin()))
            ->assertOk()
            ->assertJsonPath('data.key_configured', true)
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.misconfigured', false);
        $this->assertStringNotContainsString($this->key, $response->getContent());

        $this->setEnabled(true);
        $this->withoutKey();
        $this->getJson('/api/settings/storage-encryption-status', $this->bearer($this->admin()))
            ->assertOk()
            ->assertJsonPath('data.key_configured', false)
            ->assertJsonPath('data.misconfigured', true);
    }

    public function test_others_cannot_see_the_key_status(): void
    {
        $this->getJson('/api/settings/storage-encryption-status')->assertUnauthorized();
        $this->getJson('/api/settings/storage-encryption-status', $this->bearer(User::factory()->create()))
            ->assertForbidden();
    }

    // ── diagnostics ─────────────────────────────────────────────────────────

    public function test_diagnostics_show_the_state_and_never_the_key(): void
    {
        $this->setEnabled(true);
        putenv('STORAGE_ENCRYPTION_KEY=' . $this->key);
        $_ENV['STORAGE_ENCRYPTION_KEY'] = $_SERVER['STORAGE_ENCRYPTION_KEY'] = $this->key;

        try {
            $data = $this->actingAs($this->admin(), 'sanctum')->postJson('/api/stats/diagnostics')->assertOk()->json('data');
        } finally {
            putenv('STORAGE_ENCRYPTION_KEY');
            unset($_ENV['STORAGE_ENCRYPTION_KEY'], $_SERVER['STORAGE_ENCRYPTION_KEY']);
        }

        $path = tempnam(sys_get_temp_dir(), 'diag-zip-');
        file_put_contents($path, base64_decode($data['zip']));
        $zip = new ZipArchive();
        $zip->open($path);
        $zip->setPassword($data['key']);
        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $files[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }
        $zip->close();
        unlink($path);

        $all = implode("\n", $files);
        $this->assertStringNotContainsString($this->key, $all);
        $this->assertStringNotContainsString(base64_decode($this->key), $all);
        $this->assertArrayNotHasKey('STORAGE_ENCRYPTION_KEY', json_decode($files['environment.json'], true)['environment']);
        $this->assertSame(
            ['key_configured' => true, 'enabled' => true, 'misconfigured' => false],
            json_decode($files['storage.json'], true)['encryption']
        );
        $this->assertSame('true', json_decode($files['settings.json'], true)['settings']['storage_encryption_enabled']);
    }

    // ── commands ────────────────────────────────────────────────────────────

    private function share(array $files): Share
    {
        $owner = User::factory()->create();
        $longId = 'share-' . Str::random(8);
        $share = Share::create([
            'user_id' => $owner->id,
            'name' => 'Stored',
            'path' => $owner->id . '/' . $longId,
            'long_id' => $longId,
            'size' => array_sum(array_map('strlen', $files)),
            'file_count' => count($files),
            'expires_at' => Carbon::now()->addDays(7),
            'status' => 'ready',
        ]);
        @mkdir($share->folderPath(), 0755, true);
        foreach ($files as $name => $content) {
            file_put_contents($share->folderPath() . '/' . $name, $content);
            File::create([
                'name' => $name,
                'original_name' => $name,
                'size' => strlen($content),
                'type' => 'text/plain',
                'share_id' => $share->id,
                'storage_id' => (string) Str::uuid(),
            ]);
        }

        return $share;
    }

    private function content(string $path): string
    {
        $stream = app(StorageEncryption::class)->openStream($path);
        $bytes = stream_get_contents($stream);
        fclose($stream);

        return $bytes;
    }

    public function test_encrypt_existing_files_encrypts_files_links_zips_and_thumbnails(): void
    {
        $share = $this->share(['a.txt' => 'aaa', 'b.bin' => random_bytes(5000)]);
        $folder = $share->folderPath();
        $plainB = file_get_contents($folder . '/b.bin');

        // A clone's hard link, an old share zip and the thumbnail cache.
        $clone = dirname($folder) . '/clone';
        mkdir($clone);
        link($folder . '/a.txt', $clone . '/a.txt');
        file_put_contents($folder . '.zip', 'zip bytes');
        $thumbs = $this->storage . '/app/shares/thumbs/' . $share->id;
        mkdir($thumbs);
        file_put_contents($thumbs . '/1.webp', 'thumbnail');
        file_put_contents($thumbs . '/2.failed', '');
        file_put_contents($thumbs . '/1.webp.lock', '');

        // Left by a decryption that stopped: plaintext, removed. One still
        // being written is left alone.
        file_put_contents($folder . '/a.txt.dec-0123abcd', 'aaa');
        touch($folder . '/a.txt.dec-0123abcd', time() - 7200);
        file_put_contents($folder . '/b.bin.part-89abcdef', 'in progress');

        $this->artisan('encrypt-existing-files')->assertExitCode(0)->expectsOutputToContain('Encrypted 4 file(s).');

        foreach ([$folder . '/a.txt', $folder . '/b.bin', $folder . '.zip', $thumbs . '/1.webp'] as $path) {
            $this->assertTrue(StorageEncryption::isEncrypted($path), $path);
        }
        clearstatcache();
        $this->assertSame(fileinode($folder . '/a.txt'), fileinode($clone . '/a.txt'), 'the clone still shares the file');
        $this->assertSame('aaa', $this->content($clone . '/a.txt'));
        $this->assertSame($plainB, $this->content($folder . '/b.bin'));
        $this->assertSame('zip bytes', $this->content($folder . '.zip'));
        $this->assertSame('thumbnail', $this->content($thumbs . '/1.webp'));
        $this->assertSame('', file_get_contents($thumbs . '/2.failed'));
        $this->assertFileDoesNotExist($folder . '/a.txt.dec-0123abcd');
        $this->assertStringEqualsFile($folder . '/b.bin.part-89abcdef', 'in progress');

        // Again: nothing left to do, nothing encrypted twice.
        $this->artisan('encrypt-existing-files')->assertExitCode(0)->expectsOutputToContain('Encrypted 0 file(s).');
        $this->assertSame('aaa', $this->content($folder . '/a.txt'));
    }

    public function test_encrypt_existing_files_reports_encrypted_files_this_key_cannot_read_and_leaves_them(): void
    {
        $share = $this->share(['ours.txt' => 'ours', 'theirs.txt' => 'theirs', 'damaged.txt' => 'damaged', 'plain.txt' => 'plain']);
        $folder = $share->folderPath();
        app(StorageEncryption::class)->encryptFile($folder . '/ours.txt');
        app(StorageEncryption::class)->encryptFile($folder . '/damaged.txt');
        $damaged = file_get_contents($folder . '/damaged.txt');
        $damaged[60] = chr(ord($damaged[60]) ^ 1);
        file_put_contents($folder . '/damaged.txt', $damaged);

        // Encrypted with another key: Erugo can't tell it from a damaged file.
        config(['app.storage_encryption_key' => base64_encode(random_bytes(32))]);
        $this->app->forgetInstance(StorageEncryption::class);
        app(StorageEncryption::class)->encryptFile($folder . '/theirs.txt');
        $theirs = file_get_contents($folder . '/theirs.txt');
        config(['app.storage_encryption_key' => $this->key]);
        $this->app->forgetInstance(StorageEncryption::class);

        $this->artisan('encrypt-existing-files')
            ->expectsOutputToContain($folder . '/theirs.txt')
            ->expectsOutputToContain($folder . '/damaged.txt')
            ->expectsOutputToContain('Encrypted 1 file(s), 2 encrypted file(s) cannot be read with this key.')
            ->assertExitCode(1);

        $this->assertSame($theirs, file_get_contents($folder . '/theirs.txt'));
        $this->assertSame($damaged, file_get_contents($folder . '/damaged.txt'));
        $this->assertSame('ours', $this->content($folder . '/ours.txt'));
        $this->assertSame('plain', $this->content($folder . '/plain.txt'));
        $this->assertTrue(StorageEncryption::isEncrypted($folder . '/plain.txt'));
    }

    public function test_encrypt_and_decrypt_refuse_to_run_as_root_on_storage_owned_by_another_user(): void
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            $this->markTestSkipped('Needs to run as root');
        }
        chown($this->storage, 65534);

        $this->artisan('encrypt-existing-files')->expectsOutputToContain('run this as')->assertExitCode(1);
        $this->artisan('decrypt-files')->expectsOutputToContain('run this as')->assertExitCode(1);
    }

    public function test_a_share_file_named_like_a_temporary_file_is_still_encrypted(): void
    {
        $share = $this->share(['notes.part-0123abcd' => 'mine']);

        $this->artisan('encrypt-existing-files')->assertExitCode(0);

        $this->assertTrue(StorageEncryption::isEncrypted($share->folderPath() . '/notes.part-0123abcd'));
    }

    public function test_encrypt_existing_files_needs_a_key(): void
    {
        $share = $this->share(['a.txt' => 'aaa']);
        $this->withoutKey();

        $this->artisan('encrypt-existing-files')->assertExitCode(1);
        $this->assertStringEqualsFile($share->folderPath() . '/a.txt', 'aaa');
    }

    public function test_decrypt_files_decrypts_everything_but_wrapped_uploads(): void
    {
        $share = $this->share(['a.txt' => 'aaa', 'b.txt' => 'bbb']);
        $folder = $share->folderPath();
        $clone = dirname($folder) . '/clone';
        mkdir($clone);
        link($folder . '/a.txt', $clone . '/a.txt');
        $this->artisan('encrypt-existing-files')->assertExitCode(0);
        clearstatcache();
        $this->assertSame(fileinode($folder . '/a.txt'), fileinode($clone . '/a.txt'));

        $this->artisan('decrypt-files')
            ->assertExitCode(0)
            ->expectsOutputToContain('STORAGE_ENCRYPTION_KEY can be removed');

        $this->assertStringEqualsFile($folder . '/a.txt', 'aaa');
        $this->assertStringEqualsFile($folder . '/b.txt', 'bbb');
        clearstatcache();
        $this->assertSame(fileinode($folder . '/a.txt'), fileinode($clone . '/a.txt'), 'the clone still shares the file');
    }

    public function test_decrypt_files_keeps_an_uploaded_ciphertext_wrapped_and_says_the_key_is_still_needed(): void
    {
        $share = $this->share(['upload.bin' => 'secret']);
        $path = $share->folderPath() . '/upload.bin';
        app(StorageEncryption::class)->encryptFile($path);
        $ciphertext = file_get_contents($path);
        app(StorageEncryption::class)->protectUserFile($path);

        $this->artisan('decrypt-files')
            ->assertExitCode(1)
            ->expectsOutputToContain('Do not remove STORAGE_ENCRYPTION_KEY yet.');

        $this->assertSame($ciphertext, $this->content($path));
    }

    public function test_decrypt_files_refuses_while_encryption_is_on_or_without_a_key(): void
    {
        $share = $this->share(['a.txt' => 'aaa']);
        app(StorageEncryption::class)->encryptFile($share->folderPath() . '/a.txt');

        $this->setEnabled(true);
        $this->artisan('decrypt-files')->assertExitCode(1);
        $this->assertTrue(StorageEncryption::isEncrypted($share->folderPath() . '/a.txt'));

        $this->setEnabled(false);
        $this->withoutKey();
        $this->artisan('decrypt-files')->assertExitCode(1);
        $this->assertTrue(StorageEncryption::isEncrypted($share->folderPath() . '/a.txt'));
    }

    public function test_disk_usage_counts_encrypted_files_at_their_plain_size(): void
    {
        $share = $this->share(['a.txt' => 'aaa']);
        $path = $share->folderPath() . '/a.txt';
        app(StorageEncryption::class)->encryptFile($path);
        clearstatcache(true, $path);
        $owner = explode('/', substr($share->folderPath(), strlen(storage_path('app/shares')) + 1))[0];

        (new RecalculatePhysicalStorage())->handle();

        $usage = Cache::get(RecalculatePhysicalStorage::BY_USER)[$owner];
        $this->assertSame(3, $usage['file_bytes']);
        $this->assertSame(filesize($path), $usage['disk_bytes']);
    }
}
