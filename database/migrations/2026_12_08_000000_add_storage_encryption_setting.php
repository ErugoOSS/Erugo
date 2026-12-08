<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Whether stored files are encrypted. Off by default, and it needs
     * STORAGE_ENCRYPTION_KEY in the environment.
     *
     * The key, group and values are the same as in erugo-security
     * (https://github.com/moutonnoireu/erugo-security), so a server moving from erugo-security
     * keeps the choice its admin made there.
     */
    public function up(): void
    {
        DB::table('settings')->insertOrIgnore([
            'key' => 'storage_encryption_enabled',
            'value' => 'false',
            'previous_value' => null,
            'group' => 'system.security',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'storage_encryption_enabled')->delete();
    }
};
