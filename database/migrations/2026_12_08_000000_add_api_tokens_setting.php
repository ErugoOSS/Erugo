<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Whether people can make personal API tokens and use them on /api/v1
     * and for uploads. On by default. Turning it off stops existing tokens
     * working without deleting them.
     */
    public function up(): void
    {
        DB::table('settings')->insertOrIgnore([
            'key' => 'api_tokens_enabled',
            'value' => 'true',
            'previous_value' => null,
            'group' => 'system.security',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'api_tokens_enabled')->delete();
    }
};
