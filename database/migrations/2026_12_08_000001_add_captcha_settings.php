<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const SETTINGS = [
        'captcha_provider' => ['none', 'system.security'],
        'captcha_block_app' => ['false', 'system.security'],
        'altcha_max_number' => ['100000', 'system.security'],
        'turnstile_site_key' => ['', 'system.security'],
        'turnstile_secret_key' => ['', 'system.security'],
        'recaptcha_site_key' => ['', 'system.security'],
        'recaptcha_secret_key' => ['', 'system.security'],
    ];

    public function up(): void
    {
        foreach (self::SETTINGS as $key => [$value, $group]) {
            DB::table('settings')->insertOrIgnore([
                'key' => $key,
                'value' => $value,
                'previous_value' => null,
                'group' => $group,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Coming from erugo-security with ALTCHA on: keep it on.
        if (DB::table('settings')->where('key', 'altcha_enabled')->value('value') === 'true') {
            DB::table('settings')->where('key', 'captcha_provider')->update(['value' => 'altcha']);
        }
    }

    public function down(): void
    {
        DB::table('settings')->whereIn('key', array_keys(self::SETTINGS))->delete();
    }
};
