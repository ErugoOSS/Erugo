<?php

namespace Tests\Feature;

use App\Mail\shareCreatedMail;
use App\Mail\shareDownloadedMail;
use App\Models\Setting;
use App\Models\Share;
use App\Models\User;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The share link address (share_url_base, #212): an optional address every
 * share link starts with. Empty keeps links as they were.
 */
class ShareLinkAddressTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();

        $this->admin = User::createAccount([
            'name' => 'Admin Example',
            'email' => 'admin@example.com',
            'password' => 'password',
        ], ['active' => true, 'admin' => true]);

        $this->setValue('application_url', 'http://192.0.2.10:9998');
    }

    private function bearer(User $user): array
    {
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();
        $this->app['tymon.jwt.auth']->unsetToken();

        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user->fresh())];
    }

    private function setValue(string $key, string $value): void
    {
        Setting::where('key', $key)->update(['value' => $value]);
        app(SettingsService::class)->clearCache();
    }

    private function stored(): ?string
    {
        return Setting::where('key', 'share_url_base')->value('value');
    }

    private function saveViaWeb(string $value)
    {
        return $this->putJson('/api/settings', ['settings' => [
            ['key' => 'share_url_base', 'value' => $value],
        ]], $this->bearer($this->admin));
    }

    private function share(): Share
    {
        return Share::create([
            'user_id' => $this->admin->id,
            'name' => 'Holiday photos',
            'path' => 'shares/quiet-cloud-shrill-thunder',
            'long_id' => 'quiet-cloud-shrill-thunder',
            'size' => 1,
            'file_count' => 1,
            'expires_at' => now()->addDays(7),
        ]);
    }

    private function mails(): array
    {
        $share = $this->share();

        return [
            'shareCreatedMail' => (new shareCreatedMail($this->admin, $share, ['name' => 'Bob Example', 'email' => 'bob@example.com']))->render(),
            'shareDownloadedMail' => (new shareDownloadedMail($share))->render(),
        ];
    }

    private function pageSettings(): array
    {
        return json_decode(
            htmlspecialchars_decode(
                (string) str($this->get('/')->getContent())->match("/data-settings='([^']*)'/")
            ),
            true
        );
    }

    public function test_it_is_seeded_empty_and_links_stay_as_they_were(): void
    {
        $this->assertSame('', $this->stored());

        foreach ($this->mails() as $name => $html) {
            $this->assertStringContainsString('http://192.0.2.10:9998/shares/quiet-cloud-shrill-thunder', $html, $name);
        }

        $this->assertSame('', $this->pageSettings()['share_url_base']);

        $this->getJson('/api/app/v1/config')
            ->assertOk()
            ->assertJsonPath('data.instance.url', 'http://192.0.2.10:9998')
            ->assertJsonPath('data.instance.share_url_base', null);
    }

    public function test_when_set_emails_page_and_app_config_use_it(): void
    {
        $this->saveViaWeb('  https://files.example.com/  ')->assertOk();
        $this->assertSame('https://files.example.com', $this->stored());

        foreach ($this->mails() as $name => $html) {
            $this->assertStringContainsString('https://files.example.com/shares/quiet-cloud-shrill-thunder', $html, $name);
            $this->assertStringNotContainsString('192.0.2.10:9998/shares', $html, $name);
        }

        $this->assertSame('https://files.example.com', $this->pageSettings()['share_url_base']);

        $this->getJson('/api/app/v1/config')
            ->assertOk()
            ->assertJsonPath('data.instance.url', 'http://192.0.2.10:9998')
            ->assertJsonPath('data.instance.share_url_base', 'https://files.example.com');
    }

    public function test_a_port_is_kept_and_a_trailing_slash_dropped(): void
    {
        $this->saveViaWeb('http://192.0.2.20:8080/')->assertOk();

        $this->assertSame('http://192.0.2.20:8080', $this->stored());
        $this->assertStringContainsString(
            'http://192.0.2.20:8080/shares/quiet-cloud-shrill-thunder',
            $this->mails()['shareCreatedMail']
        );
    }

    public function test_other_email_links_keep_the_application_url(): void
    {
        $this->saveViaWeb('https://files.example.com')->assertOk();

        $html = view('emails.passwordResetMail', ['user' => $this->admin, 'token' => 'reset-token'])->render();

        $this->assertStringContainsString('http://192.0.2.10:9998/reset-password/reset-token', $html);
    }

    public function test_emptying_it_goes_back_to_the_old_links(): void
    {
        $this->saveViaWeb('https://files.example.com')->assertOk();
        $this->saveViaWeb('')->assertOk();

        $this->assertSame('', $this->stored());
        $this->assertStringContainsString(
            'http://192.0.2.10:9998/shares/quiet-cloud-shrill-thunder',
            $this->mails()['shareCreatedMail']
        );
        $this->getJson('/api/app/v1/config')->assertJsonPath('data.instance.share_url_base', null);
    }

    public static function invalidAddresses(): array
    {
        return [
            'no scheme' => ['files.example.com'],
            'other scheme' => ['ftp://files.example.com'],
            'script' => ['javascript:alert(1)'],
            'query' => ['https://files.example.com/?a=1'],
            'fragment' => ['https://files.example.com/#top'],
            'credentials' => ['https://user:secret@files.example.com'],
            'space' => ['https://files example.com'],
            'non-ASCII host' => ['https://bücher.example'],
            'underscore in host' => ['https://files_box.lan'],
            'too long' => ['https://' . str_repeat('a.', 124) . 'example.com'],
            'path' => ['https://example.com/files'],
            'path with trailing slash' => ['https://example.com/files/'],
            'two trailing slashes' => ['https://files.example.com//'],
            'dot path' => ['https://files.example.com/.'],
            'odd host characters' => ['https://files$.example.com'],
            'empty host label' => ['https://a..b.example.com'],
            'empty user' => ['https://@files.example.com'],
            'leading hyphen in host' => ['https://-files.example.com'],
        ];
    }

    #[DataProvider('invalidAddresses')]
    public function test_invalid_addresses_are_rejected_on_the_web_api(string $value): void
    {
        $this->saveViaWeb('https://files.example.com')->assertOk();

        $this->saveViaWeb($value)
            ->assertStatus(422)
            ->assertJsonPath('errors.0.key', 'share_url_base');

        $this->assertSame('https://files.example.com', $this->stored());
    }

    #[DataProvider('invalidAddresses')]
    public function test_invalid_addresses_are_rejected_on_the_app_api(string $value): void
    {
        $this->putJson('/api/app/v1/settings/shares', ['share_url_base' => $value], $this->bearer($this->admin))
            ->assertStatus(422)
            ->assertJsonValidationErrors('share_url_base');

        $this->assertSame('', $this->stored());
    }

    public function test_a_non_text_value_is_a_validation_error_on_the_app_api(): void
    {
        $this->putJson('/api/app/v1/settings/shares', ['share_url_base' => ['https://files.example.com']], $this->bearer($this->admin))
            ->assertStatus(422)
            ->assertJsonValidationErrors('share_url_base');

        $this->assertSame('', $this->stored());
    }

    public function test_app_settings_api_reads_and_writes_it(): void
    {
        $this->getJson('/api/app/v1/settings/shares', $this->bearer($this->admin))
            ->assertOk()
            ->assertJsonPath('data.share_url_base', '');

        $this->putJson('/api/app/v1/settings/shares', ['share_url_base' => 'https://files.example.com/'], $this->bearer($this->admin))
            ->assertOk()
            ->assertJsonPath('data.share_url_base', 'https://files.example.com');

        $this->assertSame('https://files.example.com', $this->stored());

        $this->putJson('/api/app/v1/settings/shares', ['share_url_base' => null], $this->bearer($this->admin))
            ->assertOk();

        $this->assertSame('', $this->stored());
    }

    public function test_only_admins_can_change_it(): void
    {
        $user = User::createAccount([
            'name' => 'User Example',
            'email' => 'user@example.com',
            'password' => 'password',
        ], ['active' => true]);

        $this->putJson('/api/settings', ['settings' => [
            ['key' => 'share_url_base', 'value' => 'https://evil.example.com'],
        ]], $this->bearer($user))->assertForbidden();

        $this->assertSame('', $this->stored());
    }
}
