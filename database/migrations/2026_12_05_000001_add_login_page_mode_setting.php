<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Which ways to sign in the login page shows:
     *
     * - all: the email and password form, then the provider and passkey
     *   buttons. This is how the page has always looked.
     * - providers_only: only the provider and passkey buttons.
     * - providers_first: the provider and passkey buttons, with a "Use email"
     *   button that brings up the email and password form.
     *
     * Suggested by @xxiten in https://github.com/ErugoOSS/Erugo/issues/328.
     */
    public function up(): void
    {
        DB::table('settings')->insertOrIgnore([
            'key' => 'login_page_mode',
            'value' => 'all',
            'previous_value' => null,
            'group' => 'system.auth',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'login_page_mode')->delete();
    }
};
