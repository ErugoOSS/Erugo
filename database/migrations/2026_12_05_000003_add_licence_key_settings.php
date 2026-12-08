<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * licence_key is the secret the admin pastes from erugo.app, stored
     * encrypted. The server uses it to fetch the licence itself and keep it
     * fresh. licence_status holds what the last fetch came back with (domain,
     * expiry, any error) as JSON, for the admin settings screen.
     */
    public function up(): void
    {
        foreach (['licence_key', 'licence_status'] as $key) {
            DB::table('settings')->insertOrIgnore([
                'key' => $key,
                'value' => '',
                'previous_value' => null,
                'group' => 'system.licence',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('settings')->whereIn('key', ['licence_key', 'licence_status'])->delete();
    }
};
