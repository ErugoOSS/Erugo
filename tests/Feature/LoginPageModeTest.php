<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\SettingsService;
use App\Settings\SettingAccess;
use App\Settings\SettingVisibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * login_page_mode: which ways to sign in the login page shows. The page does
 * the showing and hiding, so these tests only cover the setting reaching it.
 */
class LoginPageModeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function setMode(string $mode): void
    {
        Setting::where('key', 'login_page_mode')->update(['value' => $mode]);
        app(SettingsService::class)->clearCache();
    }

    public function test_it_shows_everything_by_default_and_is_public(): void
    {
        $this->assertSame('all', Setting::where('key', 'login_page_mode')->value('value'));
        $this->assertSame('system.auth', Setting::where('key', 'login_page_mode')->value('group'));
        $this->assertSame(SettingVisibility::Public, SettingAccess::visibility('login_page_mode'));
    }

    public function test_the_migration_keeps_a_choice_already_made(): void
    {
        $this->setMode('providers_first');

        $migration = require database_path('migrations/2026_12_05_000001_add_login_page_mode_setting.php');
        $migration->up();

        $this->assertSame('providers_first', Setting::where('key', 'login_page_mode')->value('value'));
        $this->assertSame(1, Setting::where('key', 'login_page_mode')->count());
    }

    public function test_the_login_page_is_told_the_mode(): void
    {
        $this->get('/')->assertSee('&quot;login_page_mode&quot;:&quot;all&quot;', false);

        $this->setMode('providers_only');
        $this->get('/')->assertSee('&quot;login_page_mode&quot;:&quot;providers_only&quot;', false);
    }
}
