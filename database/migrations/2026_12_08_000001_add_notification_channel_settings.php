<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Two settings for notification channels:
     *
     * - notification_channels_user_enabled: whether people who aren't admins
     *   can set up channels of their own. On by default.
     * - notification_channels_allow_private: whether those channels may send
     *   to private addresses (localhost, 192.168.x.x and the like). Off by
     *   default, so a user can't make the server call things on its own
     *   network. Admins' channels always can.
     */
    private const SETTINGS = [
        'notification_channels_user_enabled' => 'true',
        'notification_channels_allow_private' => 'false',
    ];

    public function up(): void
    {
        foreach (self::SETTINGS as $key => $value) {
            DB::table('settings')->insertOrIgnore([
                'key' => $key,
                'value' => $value,
                'previous_value' => null,
                'group' => 'system.notifications',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('settings')->whereIn('key', array_keys(self::SETTINGS))->delete();
    }
};
