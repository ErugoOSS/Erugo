<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether the share.expiring event has gone to notification channels.
     *
     * This is kept apart from sent_expiry_warning, which is about the email.
     * With the email turned off that flag is never set, and the event still
     * has to go out, once.
     */
    public function up(): void
    {
        Schema::table('shares', function (Blueprint $table) {
            $table->boolean('sent_expiry_notification')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('shares', function (Blueprint $table) {
            $table->dropColumn('sent_expiry_notification');
        });
    }
};
