<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which files each download took. Older downloads keep both empty.
     */
    public function up(): void
    {
        Schema::table('downloads', function (Blueprint $table) {
            // How many files were sent.
            $table->unsignedInteger('file_count')->nullable()->after('user_agent');
            // Their names, or null when it was every file of the share.
            $table->mediumText('files')->nullable()->after('file_count');
        });
    }

    public function down(): void
    {
        Schema::table('downloads', function (Blueprint $table) {
            $table->dropColumn(['file_count', 'files']);
        });
    }
};
