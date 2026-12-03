<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// Erugo 2027 is the default theme from 0.4.0. Fresh installs get it, and
// servers still on Erugo 2026 as shipped are moved to it once. Anyone who
// chose another theme or edited Erugo 2026 keeps theirs.
class ThemeRefreshTest extends TestCase
{
    use RefreshDatabase;

    private function runSwitch(): void
    {
        $migration = require database_path('migrations/2026_12_04_000000_switch_stock_theme_to_erugo_2027.php');
        $migration->up();
    }

    private function activeTheme(): ?string
    {
        return DB::table('themes')->where('active', true)->value('name');
    }

    private function serverOn(string $name): void
    {
        $this->seed();
        DB::table('themes')->update(['active' => false]);
        DB::table('themes')->where('name', $name)->update(['active' => true]);
    }

    public function test_a_fresh_install_gets_erugo_2027(): void
    {
        $this->seed();

        $this->assertSame('Erugo 2027', $this->activeTheme());
        $this->assertSame(1, DB::table('themes')->where('active', true)->count());
    }

    public function test_a_server_on_stock_erugo_2026_moves_to_erugo_2027(): void
    {
        $this->serverOn('Erugo 2026');
        // An upgrade from 0.3.x doesn't have the new row until themes.sql runs.
        DB::table('themes')->where('name', 'Erugo 2027')->delete();

        $this->runSwitch();

        $this->assertSame('Erugo 2027', $this->activeTheme());
        $this->assertSame(1, DB::table('themes')->where('active', true)->count());
        $this->assertTrue((bool) DB::table('themes')->where('name', 'Erugo 2027')->value('bundled'));
    }

    public function test_activating_erugo_2026_again_still_counts_as_stock(): void
    {
        $this->serverOn('Erugo 2026');
        DB::table('themes')->where('name', 'Erugo 2026')->update(['updated_at' => '2026-02-01 10:00:00']);

        $this->runSwitch();

        $this->assertSame('Erugo 2027', $this->activeTheme());
    }

    public function test_erugo_2026_from_0_2_0_without_status_colours_moves_too(): void
    {
        $this->serverOn('Erugo 2026');
        $theme = json_decode(DB::table('themes')->where('name', 'Erugo 2026')->value('theme'), true);
        unset($theme['status']);
        DB::table('themes')->where('name', 'Erugo 2026')->update(['theme' => json_encode($theme)]);

        $this->runSwitch();

        $this->assertSame('Erugo 2027', $this->activeTheme());
    }

    public function test_an_edited_erugo_2026_is_kept(): void
    {
        $this->serverOn('Erugo 2026');
        $theme = json_decode(DB::table('themes')->where('name', 'Erugo 2026')->value('theme'), true);
        $theme['links']['default'] = '#123456';
        DB::table('themes')->where('name', 'Erugo 2026')->update(['theme' => json_encode($theme)]);

        $this->runSwitch();

        $this->assertSame('Erugo 2026', $this->activeTheme());
    }

    public function test_another_theme_is_kept(): void
    {
        $this->serverOn('Dracula');

        $this->runSwitch();

        $this->assertSame('Dracula', $this->activeTheme());
    }

    public function test_running_it_twice_leaves_one_active_theme(): void
    {
        $this->serverOn('Erugo 2026');
        $this->runSwitch();
        DB::table('themes')->update(['active' => false]);
        DB::table('themes')->where('name', 'Erugo 2026')->update(['active' => true]);

        // A migration only runs once, so switching back to Erugo 2026 later
        // sticks. If up() did run again it must still leave one active theme.
        $this->runSwitch();

        $this->assertSame(1, DB::table('themes')->where('active', true)->count());
    }
}
