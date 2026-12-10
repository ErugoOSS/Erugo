<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The address share links start with (Settings > System > Shares), for
     * people who upload over a LAN address or serve shares from a different
     * domain than the app. Empty by default: links keep starting with the
     * address Erugo is used on. See App\Support\ShareLinks and
     * https://github.com/ErugoOSS/Erugo/issues/212.
     */
    public function up(): void
    {
        DB::table('settings')->insertOrIgnore([
            'key' => 'share_url_base',
            'value' => '',
            'previous_value' => null,
            'group' => 'system.shares',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'share_url_base')->delete();
    }
};
