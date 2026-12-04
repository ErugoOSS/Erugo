<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Where the upload panel sits (left, right, centre, or docked to an edge)
     * and whether My Shares shows in the space beside it.
     *
     * The admin sets the default in Branding. Each user can override both in
     * their profile; null on the user means "use the admin's default".
     */
    public function up(): void
    {
        DB::table('settings')->insertOrIgnore([
            [
                'key' => 'upload_layout',
                'value' => 'left',
                'previous_value' => null,
                'group' => 'ui.layout',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'key' => 'upload_show_my_shares',
                'value' => 'false',
                'previous_value' => null,
                'group' => 'ui.layout',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        Schema::table('users', function (Blueprint $table) {
            $table->string('upload_layout', 20)->nullable();
            $table->boolean('upload_show_my_shares')->nullable();
        });
    }

    public function down(): void
    {
        DB::table('settings')->whereIn('key', ['upload_layout', 'upload_show_my_shares'])->delete();

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['upload_layout', 'upload_show_my_shares']);
        });
    }
};
