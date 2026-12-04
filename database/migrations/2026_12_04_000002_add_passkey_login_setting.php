<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Whether people can sign in with just a passkey, without their email
     * and password. Off by default.
     *
     * The key, group and values are the same as in erugo-security
     * (https://github.com/moutonnoireu/erugo-security), so a server moving from erugo-security
     * keeps the choice its admin made there.
     */
    public function up(): void
    {
        DB::table('settings')->insertOrIgnore([
            'key' => 'passkey_login_enabled',
            'value' => 'false',
            'previous_value' => null,
            'group' => 'system.security',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'passkey_login_enabled')->delete();
    }
};
