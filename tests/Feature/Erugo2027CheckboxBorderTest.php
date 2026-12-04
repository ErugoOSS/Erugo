<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// Erugo 2027 shipped in 0.4.0 with no border on unchecked checkboxes. The
// migration adds one to installed copies that haven't been edited.
class Erugo2027CheckboxBorderTest extends TestCase
{
    use RefreshDatabase;

    private function runMigration(): void
    {
        $migration = require database_path('migrations/2026_12_05_000000_add_checkbox_border_to_erugo_2027.php');
        $migration->up();
    }

    private function storedTheme(): array
    {
        return json_decode(DB::table('themes')->where('name', 'Erugo 2027')->value('theme'), true);
    }

    // Puts Erugo 2027 back the way 0.4.0 installed it, with $change applied
    private function installedFrom040(?callable $change = null): void
    {
        $this->seed();
        $theme = $this->storedTheme();
        unset($theme['checkbox']['border']);
        if ($change) {
            $change($theme);
        }
        DB::table('themes')->where('name', 'Erugo 2027')->update(['theme' => json_encode($theme)]);
    }

    public function test_a_fresh_install_already_has_the_border(): void
    {
        $this->seed();

        $this->assertSame('#8E7A9C', $this->storedTheme()['checkbox']['border']);
    }

    public function test_erugo_2027_from_0_4_0_gets_the_border(): void
    {
        $this->installedFrom040();

        $this->runMigration();

        $this->assertSame('#8E7A9C', $this->storedTheme()['checkbox']['border']);
    }

    public function test_an_edited_erugo_2027_is_kept(): void
    {
        $this->installedFrom040(function (&$theme) {
            $theme['links']['default'] = '#123456';
        });

        $this->runMigration();

        $theme = $this->storedTheme();
        $this->assertArrayNotHasKey('border', $theme['checkbox']);
        $this->assertSame('#123456', $theme['links']['default']);
    }

    public function test_nothing_happens_without_erugo_2027(): void
    {
        $this->seed();
        DB::table('themes')->where('name', 'Erugo 2027')->delete();

        $this->runMigration();

        $this->assertFalse(DB::table('themes')->where('name', 'Erugo 2027')->exists());
    }
}
