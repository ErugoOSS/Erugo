<?php

namespace Tests\Feature;

use App\Models\File;
use App\Models\Setting;
use App\Models\Share;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The app API (/api/app/v1) gets the same protection as the web API for the
 * fixes in 0.2.16 to 0.3.1 that only went into the web controllers: secret
 * settings, "null" settings values, share passwords, background uploads and
 * live share settings.
 */
class AppApiSecurityParityTest extends TestCase
{
    use RefreshDatabase;

    private const SMTP_PASSWORD = 'smtp-password-do-not-leak';

    private User $admin;

    private string $sharePath;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
        Queue::fake();

        Setting::where('key', 'smtp_password')->update(['value' => self::SMTP_PASSWORD]);

        $this->admin = User::createAccount([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'password',
        ], ['active' => true, 'admin' => true]);
    }

    protected function tearDown(): void
    {
        if (isset($this->sharePath) && is_dir($this->sharePath)) {
            array_map('unlink', glob($this->sharePath . '/*'));
            rmdir($this->sharePath);
        }
        parent::tearDown();
    }

    private function bearer(User $user): array
    {
        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user)];
    }

    private function storedSetting(string $key): ?string
    {
        return Setting::where('key', $key)->value('value');
    }

    // SMTP password

    public function test_smtp_settings_never_send_the_stored_password(): void
    {
        $response = $this->getJson('/api/app/v1/settings/smtp', $this->bearer($this->admin))
            ->assertOk()
            ->assertJsonPath('data.smtp_password', '********')
            ->assertJsonPath('data.smtp_password_set', true);

        $this->assertStringNotContainsString(self::SMTP_PASSWORD, $response->getContent());
    }

    public function test_smtp_settings_say_when_no_password_is_stored(): void
    {
        Setting::where('key', 'smtp_password')->update(['value' => '']);

        $this->getJson('/api/app/v1/settings/smtp', $this->bearer($this->admin))
            ->assertOk()
            ->assertJsonPath('data.smtp_password', null)
            ->assertJsonPath('data.smtp_password_set', false);
    }

    public static function unchangedPasswords(): array
    {
        return [
            'the mask' => ['********'],
            'empty' => [''],
            'null' => [null],
        ];
    }

    #[DataProvider('unchangedPasswords')]
    public function test_smtp_save_keeps_the_password_unless_a_new_one_is_sent(?string $sent): void
    {
        // Changing the host would need the password again (see
        // AdminSecretsAndSvgTest), so change the sender name.
        $response = $this->putJson('/api/app/v1/settings/smtp', [
            'smtp_sender_name' => 'Erugo Mailer',
            'smtp_password' => $sent,
        ], $this->bearer($this->admin))->assertOk();

        $this->assertSame(self::SMTP_PASSWORD, $this->storedSetting('smtp_password'));
        $this->assertSame('Erugo Mailer', $this->storedSetting('smtp_sender_name'));
        $this->assertStringNotContainsString(self::SMTP_PASSWORD, $response->getContent());
    }

    public function test_smtp_save_changes_the_password_when_a_new_one_is_sent(): void
    {
        $response = $this->putJson('/api/app/v1/settings/smtp', [
            'smtp_password' => 'brand-new-password',
        ], $this->bearer($this->admin))
            ->assertOk()
            ->assertJsonPath('data.smtp_password', '********');

        $this->assertSame('brand-new-password', $this->storedSetting('smtp_password'));
        $this->assertStringNotContainsString('brand-new-password', $response->getContent());
    }

    public function test_smtp_password_is_only_removed_when_asked(): void
    {
        $this->putJson('/api/app/v1/settings/smtp', [
            'clear_smtp_password' => true,
        ], $this->bearer($this->admin))
            ->assertOk()
            ->assertJsonPath('data.smtp_password_set', false);

        $this->assertSame('', (string) $this->storedSetting('smtp_password'));
    }

    public function test_smtp_settings_are_admin_only(): void
    {
        $user = User::createAccount([
            'name' => 'User',
            'email' => 'user@example.com',
            'password' => 'password',
        ], ['active' => true]);

        $this->getJson('/api/app/v1/settings/smtp', $this->bearer($user))->assertForbidden();
    }

    // "null" settings values

    public function test_settings_save_does_not_store_the_text_null(): void
    {
        $this->putJson('/api/app/v1/settings/smtp', [
            'smtp_sender_name' => 'null',
        ], $this->bearer($this->admin))->assertOk();

        $this->assertNotSame('null', $this->storedSetting('smtp_sender_name'));
        $this->assertSame('', (string) $this->storedSetting('smtp_sender_name'));
    }

    // Share passwords

    private function makeShare(?string $password, ?User $owner = null): Share
    {
        $owner ??= User::createAccount([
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

        $this->getJson("/api/app/v1/shares/{$share->long_id}")
            ->assertOk()
            ->assertJsonPath('data.share.name', 'Q3 layoffs')
            ->assertJsonPath('data.share.files.0.name', 'secret-plans.txt');
    }

    public function test_protected_share_without_password_shows_nothing_about_its_contents(): void
    {
        $share = $this->makeShare('hunter2');

        $response = $this->getJson("/api/app/v1/shares/{$share->long_id}")
            ->assertOk()
            ->assertJsonPath('code', 'SHARE_PASSWORD_REQUIRED')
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

        $response = $this->getJson("/api/app/v1/shares/{$share->long_id}", ['X-Share-Password' => 'wrong'])
            ->assertStatus(401)
            ->assertJsonPath('code', 'SHARE_PASSWORD_INVALID');

        $this->assertStringNotContainsString('Q3 layoffs', $response->getContent());
    }

    public function test_protected_share_with_right_password_shows_its_details(): void
    {
        $share = $this->makeShare('hunter2');

        $this->getJson("/api/app/v1/shares/{$share->long_id}", ['X-Share-Password' => 'hunter2'])
            ->assertOk()
            ->assertJsonPath('data.share.name', 'Q3 layoffs')
            ->assertJsonPath('data.share.files.0.name', 'secret-plans.txt')
            ->assertJsonMissingPath('data.share.locked');
    }

    public function test_owner_sees_their_own_protected_share_without_the_password(): void
    {
        $owner = User::createAccount([
            'name' => 'Owner',
            'email' => 'owner@example.com',
            'password' => 'password',
        ], ['active' => true]);
        $share = $this->makeShare('hunter2', $owner);

        $this->getJson("/api/app/v1/shares/{$share->long_id}", $this->bearer($owner))
            ->assertOk()
            ->assertJsonPath('data.share.name', 'Q3 layoffs');
    }

    public function test_someone_else_signed_in_still_needs_the_password(): void
    {
        $share = $this->makeShare('hunter2');
        $other = User::createAccount([
            'name' => 'Other',
            'email' => 'other@example.com',
            'password' => 'password',
        ], ['active' => true]);

        $this->getJson("/api/app/v1/shares/{$share->long_id}", $this->bearer($other))
            ->assertOk()
            ->assertJsonPath('data.share.locked', true);
    }

    public function test_protected_share_downloads_with_the_password_in_a_header(): void
    {
        $share = $this->makeShare('hunter2');

        $this->get("/api/app/v1/shares/{$share->long_id}/download", ['X-Share-Password' => 'hunter2'])
            ->assertOk();
    }

    public function test_protected_share_downloads_with_the_password_posted(): void
    {
        $share = $this->makeShare('hunter2');

        $this->post("/api/app/v1/shares/{$share->long_id}/download", ['password' => 'hunter2'])
            ->assertOk();
    }

    public function test_protected_share_download_still_takes_the_old_query_parameter(): void
    {
        $share = $this->makeShare('hunter2');

        $this->get("/api/app/v1/shares/{$share->long_id}/download?password=hunter2")
            ->assertOk();
    }

    public function test_protected_share_download_without_password_is_refused(): void
    {
        $share = $this->makeShare('hunter2');

        $this->getJson("/api/app/v1/shares/{$share->long_id}/download")
            ->assertStatus(401)
            ->assertJsonPath('code', 'SHARE_PASSWORD_REQUIRED');
    }

    // Background uploads

    // UploadedFile::fake() reports a MIME type based on the file name, which
    // would hide the content checks. A real temp file makes Laravel and finfo
    // read the contents.
    private function realFile(string $name, string $contents): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'bg');
        file_put_contents($path, $contents);

        return new UploadedFile($path, $name, null, null, true);
    }

    private function pngBytes(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    }

    private function uploadBackground(UploadedFile $file)
    {
        return $this->post(
            '/api/app/v1/branding/backgrounds',
            ['background' => $file],
            $this->bearer($this->admin) + ['Accept' => 'application/json']
        );
    }

    public function test_real_background_image_is_accepted(): void
    {
        Storage::fake('backgrounds');

        $this->uploadBackground($this->realFile('sky.png', $this->pngBytes()))
            ->assertOk()
            ->assertJsonPath('data.filename', 'sky.png');

        Storage::disk('backgrounds')->assertExists('sky.png');
    }

    public function test_background_with_an_html_name_is_refused(): void
    {
        Storage::fake('backgrounds');

        // A real PNG with HTML on the end passes the content checks, but would
        // be served as HTML because of its name.
        $this->uploadBackground($this->realFile('page.html', $this->pngBytes() . '<script>alert(1)</script>'))
            ->assertStatus(422);

        Storage::disk('backgrounds')->assertMissing('page.html');
    }

    public function test_background_that_is_not_an_image_is_refused(): void
    {
        Storage::fake('backgrounds');

        $this->uploadBackground($this->realFile('sky.png', '<?php echo "hi"; ?>'))
            ->assertStatus(422);

        Storage::disk('backgrounds')->assertMissing('sky.png');
    }

    // Live share settings

    public function test_config_hides_live_share_limits_while_live_shares_are_off(): void
    {
        config(['erugo.liveshares' => false]);

        $this->getJson('/api/app/v1/config')
            ->assertOk()
            ->assertJsonPath('data.features.liveshares_enabled', false)
            ->assertJsonPath('data.limits.liveshare_max_size_bytes', null)
            ->assertJsonPath('data.limits.liveshare_max_size_formatted', null)
            ->assertJsonPath('data.limits.liveshare_max_files_per_user', null);
    }

    public function test_config_shows_live_share_limits_while_live_shares_are_on(): void
    {
        config(['erugo.liveshares' => true]);

        $limits = $this->getJson('/api/app/v1/config')
            ->assertOk()
            ->json('data.limits');

        $this->assertIsInt($limits['liveshare_max_size_bytes']);
        $this->assertIsInt($limits['liveshare_max_files_per_user']);
    }
}
