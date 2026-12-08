<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Erugo 2027 shipped without a border on unchecked checkboxes, and their fill
 * matched the settings page, so they couldn't be seen. themes.sql now gives
 * them one, but it never overwrites a theme that's already installed. Add the
 * border to installed copies, unless someone has edited the theme since.
 */
return new class extends Migration
{
    public function up(): void
    {
        $row = DB::table('themes')->where('name', 'Erugo 2027')->first(['id', 'theme']);
        if (!$row) {
            return;
        }

        $sql = file_get_contents(base_path('themes.sql'));
        if (!preg_match("/'Erugo 2027',\\s*'(\\{.*?\\n\\})\\s*\\n',/s", $sql, $m)) {
            return;
        }

        $current = json_decode($m[1], true);
        $stored = json_decode($row->theme, true);
        if (!is_array($current) || !is_array($stored)) {
            return;
        }

        $shipped = $current;
        unset($shipped['checkbox']['border']);

        // Compare colours rather than text, so key order and spacing don't matter
        if ($stored != $shipped) {
            return;
        }

        DB::table('themes')->where('id', $row->id)->update([
            'theme' => json_encode($current, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Nothing to undo: the extra border does no harm on older versions.
    }
};
