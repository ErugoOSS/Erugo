<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('shares') && !Schema::hasColumn('shares', 'download_speed_limit_kbps')) {
            Schema::table('shares', function (Blueprint $table) {
                // Kilobits per second. NULL/0 means unlimited.
                $table->unsignedBigInteger('download_speed_limit_kbps')->nullable();
            });
        }

        if (Schema::hasTable('reverse_share_invites') && !Schema::hasColumn('reverse_share_invites', 'upload_speed_limit_kbps')) {
            Schema::table('reverse_share_invites', function (Blueprint $table) {
                // Kilobits per second. NULL/0 means unlimited.
                $table->unsignedBigInteger('upload_speed_limit_kbps')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('shares') && Schema::hasColumn('shares', 'download_speed_limit_kbps')) {
            Schema::table('shares', function (Blueprint $table) {
                $table->dropColumn('download_speed_limit_kbps');
            });
        }

        if (Schema::hasTable('reverse_share_invites') && Schema::hasColumn('reverse_share_invites', 'upload_speed_limit_kbps')) {
            Schema::table('reverse_share_invites', function (Blueprint $table) {
                $table->dropColumn('upload_speed_limit_kbps');
            });
        }
    }
};
