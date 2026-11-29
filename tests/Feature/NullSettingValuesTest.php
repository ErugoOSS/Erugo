<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Empty settings used to be saved as the text "null", which then showed up
 * in raw reads such as the sender name on outgoing email.
 */
class NullSettingValuesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
    }

    private function adminToken(): string
    {
        User::createAccount([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'password',
        ], ['active' => true, 'admin' => true]);

        return $this->postJson('/api/auth/login', [
            'email' => 'admin@example.com',
            'password' => 'password',
        ])->assertOk()->json('data.access_token');
    }

    private function value(string $key): ?string
    {
        return Setting::where('key', $key)->value('value');
    }

    public function test_saving_the_text_null_stores_a_real_null(): void
    {
        $token = $this->adminToken();

        $this->withToken($token)->putJson('/api/settings', [
            'settings' => [
                ['key' => 'smtp_sender_name', 'value' => 'null'],
                ['key' => 'smtp_username', 'value' => 'null'],
            ],
        ])->assertOk();

        $this->assertNull($this->value('smtp_sender_name'));
        $this->assertNull($this->value('smtp_username'));
    }

    public function test_the_text_null_does_not_overwrite_a_secret(): void
    {
        Setting::where('key', 'smtp_password')->update(['value' => 'kept-password']);
        $token = $this->adminToken();

        // What a browser tab running the old settings screen would send.
        $this->withToken($token)->putJson('/api/settings', [
            'settings' => [['key' => 'smtp_password', 'value' => 'null']],
        ])->assertOk();

        $this->assertSame('kept-password', $this->value('smtp_password'));
    }

    public function test_migration_turns_stored_null_text_into_null(): void
    {
        Setting::whereIn('key', ['smtp_sender_name', 'smtp_host'])->update(['value' => 'null']);
        Setting::where('key', 'smtp_username')->update(['value' => 'someone']);

        // Warm the settings cache so we can check the migration clears it.
        $service = app(SettingsService::class);
        $this->assertSame('null', $service->getMailSettings()['from_name']);

        $migration = require database_path('migrations/2026_11_29_000000_clear_null_string_settings.php');
        $migration->up();

        $this->assertNull($this->value('smtp_sender_name'));
        $this->assertNull($this->value('smtp_host'));
        $this->assertSame('someone', $this->value('smtp_username'));
        $this->assertNull($service->getMailSettings()['from_name']);
    }
}
