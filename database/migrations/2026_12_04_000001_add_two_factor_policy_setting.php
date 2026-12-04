<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Who must use two-factor authentication: none, admins or everyone.
     *
     * The key, group and values are the same as in erugo-security
     * (https://github.com/moutonnoireu/erugo-security), so a server moving from erugo-security
     * keeps the choice its admin made there.
     */
    public function up(): void
    {
        DB::table('settings')->insertOrIgnore([
            'key' => 'mfa_required_for',
            'value' => 'none',
            'previous_value' => null,
            'group' => 'system.security',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'mfa_required_for')->delete();
    }
};
