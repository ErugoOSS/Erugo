<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Saving a setting copied the old value into previous_value, passwords
 * included. Nothing reads an old password, so clear the copies already
 * stored. (On SQLite the old bytes can linger in free pages until the file is
 * vacuumed; this clears the column, it doesn't scrub the file.)
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('settings')
            ->whereIn('key', ['smtp_password', 'licence_key'])
            ->update(['previous_value' => null]);
    }

    public function down(): void
    {
        // The old values are gone and stay gone.
    }
};
