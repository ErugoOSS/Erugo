<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Erugo 2027 replaces Erugo 2026 as the default theme. Servers still using
 * Erugo 2026 exactly as it shipped move to Erugo 2027. Anyone who picked a
 * different theme, or saved changes to Erugo 2026, keeps what they have.
 */
return new class extends Migration
{
    // Every bundled theme row is inserted with this timestamp. Saving the
    // theme from the editor updates it, so a different value means edited.
    private const ERUGO_2026_SHIPPED_AT = '2025-11-29 00:00:00';

    public function up(): void
    {
        $active = DB::table('themes')->where('active', true)->get(['id', 'name', 'updated_at']);
        if ($active->count() !== 1) {
            return;
        }

        $current = $active->first();
        if ($current->name !== 'Erugo 2026' || (string) $current->updated_at !== self::ERUGO_2026_SHIPPED_AT) {
            return;
        }

        // The seeder adds new bundled themes, but it runs after migrations.
        DB::unprepared(file_get_contents(base_path('themes.sql')));

        $new = DB::table('themes')->where('name', 'Erugo 2027')->value('id');
        if (!$new) {
            return;
        }

        DB::transaction(function () use ($current, $new) {
            DB::table('themes')->where('id', $current->id)->update(['active' => false]);
            DB::table('themes')->where('id', $new)->update(['active' => true]);
        });
    }

    public function down(): void
    {
        // Nothing to undo: the theme can be changed back in Branding.
    }
};
