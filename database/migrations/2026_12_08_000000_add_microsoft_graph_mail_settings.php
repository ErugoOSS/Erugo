<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Mail can go out through Microsoft 365 with the Graph API instead of
     * SMTP. mail_transport says which; it starts as smtp, so nothing changes
     * for existing installs. The mail_graph_* settings hold the Entra app
     * registration and the mailbox to send as. mail_graph_client_secret is a
     * secret setting like smtp_password (see SettingAccess).
     *
     * They are in the system.smtp group so the app API's /settings/smtp
     * returns and takes them along with the SMTP settings.
     */
    private const KEYS = [
        'mail_transport' => 'smtp',
        'mail_graph_tenant_id' => '',
        'mail_graph_client_id' => '',
        'mail_graph_client_secret' => '',
        'mail_graph_sender' => '',
    ];

    public function up(): void
    {
        foreach (self::KEYS as $key => $value) {
            DB::table('settings')->insertOrIgnore([
                'key' => $key,
                'value' => $value,
                'previous_value' => null,
                'group' => 'system.smtp',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('settings')->whereIn('key', array_keys(self::KEYS))->delete();
    }
};
