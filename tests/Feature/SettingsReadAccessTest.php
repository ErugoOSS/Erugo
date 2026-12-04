<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Before 0.2.16 the settings read routes sent every
 * setting, the SMTP password included, to any signed-in user. The routes are
 * still open to all signed-in users, because the web UI reads its public
 * settings through them, so these tests follow the report's steps and check
 * that nothing past the public settings comes back.
 */
class SettingsReadAccessTest extends TestCase
{
    use RefreshDatabase;

    private const SMTP_PASSWORD = 'smtp-password-do-not-leak';

    private const SMTP_USERNAME = 'mailer@example.com';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();

        Setting::where('key', 'smtp_password')->update(['value' => self::SMTP_PASSWORD]);
        Setting::where('key', 'smtp_username')->update(['value' => self::SMTP_USERNAME]);
        Setting::where('key', 'smtp_host')->update(['value' => 'smtp.example.com']);
    }

    /**
     * The kinds of low-privilege account the report lists.
     */
    public static function nonAdminAccounts(): array
    {
        return [
            'plain user' => [['active' => true]],
            'self-registered user' => [['active' => true, 'is_restricted' => true]],
            'reverse-share guest' => [['active' => true, 'is_guest' => true, 'is_restricted' => true]],
        ];
    }

    private function headersFor(array $flags): array
    {
        $user = User::createAccount([
            'name' => 'Not An Admin',
            'email' => 'user' . uniqid() . '@example.com',
            'password' => 'password',
        ], $flags + ['admin' => false]);

        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user)];
    }

    private function assertNoSmtpCredentials(string $body): void
    {
        $this->assertStringNotContainsString(self::SMTP_PASSWORD, $body);
        $this->assertStringNotContainsString(self::SMTP_USERNAME, $body);
        $this->assertStringNotContainsString('smtp.example.com', $body);
    }

    #[DataProvider('nonAdminAccounts')]
    public function test_single_read_of_smtp_password_is_forbidden(array $flags): void
    {
        $response = $this->getJson('/api/settings/smtp_password', $this->headersFor($flags))
            ->assertForbidden();

        $this->assertNoSmtpCredentials($response->getContent());
    }

    #[DataProvider('nonAdminAccounts')]
    public function test_single_read_of_every_smtp_setting_is_forbidden(array $flags): void
    {
        $headers = $this->headersFor($flags);

        foreach (Setting::where('group', 'system.smtp')->pluck('key') as $key) {
            $this->getJson("/api/settings/{$key}", $headers)->assertForbidden();
        }
    }

    #[DataProvider('nonAdminAccounts')]
    public function test_group_read_of_smtp_returns_nothing(array $flags): void
    {
        $response = $this->getJson('/api/settings/group/system.smtp', $this->headersFor($flags))
            ->assertOk()
            ->assertJsonCount(0, 'data.settings');

        $this->assertNoSmtpCredentials($response->getContent());
    }

    #[DataProvider('nonAdminAccounts')]
    public function test_wildcard_group_reads_leave_out_smtp(array $flags): void
    {
        $headers = $this->headersFor($flags);

        foreach (['system.*', 'system.smtp.*', '%.*', '*'] as $group) {
            $response = $this->getJson('/api/settings/group/' . rawurlencode($group), $headers);

            $this->assertNoSmtpCredentials($response->getContent());
        }
    }

    #[DataProvider('nonAdminAccounts')]
    public function test_no_settings_group_gives_away_smtp_credentials(array $flags): void
    {
        $headers = $this->headersFor($flags);

        foreach (Setting::query()->distinct()->pluck('group') as $group) {
            $response = $this->getJson('/api/settings/group/' . rawurlencode($group), $headers)
                ->assertOk();

            $this->assertNoSmtpCredentials($response->getContent());
        }
    }

    #[DataProvider('nonAdminAccounts')]
    public function test_public_settings_still_read(array $flags): void
    {
        // The web UI needs these, which is why the read routes can't simply be
        // made admin-only as the report suggests.
        $this->getJson('/api/settings/application_name', $this->headersFor($flags))
            ->assertOk();
    }

    #[DataProvider('nonAdminAccounts')]
    public function test_app_api_smtp_settings_are_forbidden(array $flags): void
    {
        $response = $this->getJson('/api/app/v1/settings/smtp', $this->headersFor($flags))
            ->assertForbidden();

        $this->assertNoSmtpCredentials($response->getContent());
    }

    public function test_app_config_gives_away_no_smtp_credentials(): void
    {
        $this->assertNoSmtpCredentials($this->getJson('/api/app/v1/config')->assertOk()->getContent());
    }

    public function test_signed_out_reads_are_refused(): void
    {
        $this->getJson('/api/settings/smtp_password')->assertUnauthorized();
        $this->getJson('/api/settings/group/system.smtp')->assertUnauthorized();
    }
}
