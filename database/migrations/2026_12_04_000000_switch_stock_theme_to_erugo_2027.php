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
    public function up(): void
    {
        $active = DB::table('themes')->where('active', true)->get(['id', 'name', 'theme']);
        if ($active->count() !== 1) {
            return;
        }

        $current = $active->first();
        if ($current->name !== 'Erugo 2026') {
            return;
        }

        $sql = file_get_contents(base_path('themes.sql'));
        if (!$this->isShippedErugo2026(json_decode($current->theme, true), $sql)) {
            return;
        }

        // The seeder adds new bundled themes, but it runs after migrations.
        DB::unprepared($sql);

        $new = DB::table('themes')->where('name', 'Erugo 2027')->value('id');
        if (!$new) {
            return;
        }

        DB::transaction(function () use ($current, $new) {
            DB::table('themes')->where('id', $current->id)->update(['active' => false]);
            DB::table('themes')->where('id', $new)->update(['active' => true]);
        });
    }

    // Compare colours, not timestamps: activating a theme also bumps its
    // updated_at. 0.2.0 shipped Erugo 2026 without the status colours, and
    // themes.sql never overwrites an existing row, so accept that too.
    private function isShippedErugo2026(?array $stored, string $sql): bool
    {
        if (!$stored || !preg_match("/'Erugo 2026',\\s*'(\\{.*?\\n\\})\\s*\\n',/s", $sql, $m)) {
            return false;
        }

        $shipped = json_decode($m[1], true);
        if (!is_array($shipped)) {
            return false;
        }

        return $stored == $shipped || $stored == array_diff_key($shipped, ['status' => true]);
    }

    public function down(): void
    {
        // Nothing to undo: the theme can be changed back in Branding.
    }
};
