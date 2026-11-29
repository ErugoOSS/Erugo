<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The settings screen used to save empty values as the text "null". On a
     * fresh install that hit the SMTP host, username, sender name and sender
     * address the first time an admin saved, and the sender name then showed
     * as "null" on outgoing email.
     *
     * Every part of the app that reads settings through the usual helpers
     * already treats "null" as empty, so turning it into a real null changes
     * nothing there. It fixes the places that read the raw value.
     */
    public function up(): void
    {
        $updated = DB::table('settings')->where('value', 'null')->update(['value' => null]);

        if ($updated > 0) {
            // SettingsService caches every setting forever, so drop the copy
            // that still has "null" in it.
            Cache::forget('settings_all');
        }
    }

    public function down(): void
    {
        // Nothing to undo: "null" and null meant the same thing.
    }
};
