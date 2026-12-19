<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Where the logo at the top of the page links to. Empty keeps the link to
     * this site's main page, as it has always been.
     *
     * Asked for in https://github.com/ErugoOSS/Erugo/issues/405.
     */
    public function up(): void
    {
        DB::table('settings')->insertOrIgnore([
            'key' => 'logo_link_url',
            'value' => null,
            'previous_value' => null,
            'group' => 'ui.logo',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'logo_link_url')->delete();
    }
};
