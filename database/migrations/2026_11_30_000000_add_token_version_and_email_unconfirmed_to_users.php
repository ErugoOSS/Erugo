<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Goes up by one whenever the password changes. Every JWT carries
            // the value it was issued with, and tokens with an older value
            // are refused, so a password change signs out every session.
            $table->unsignedInteger('token_version')->default(0);
            // Set when users change their own email, until they prove they
            // own the new address. Erugo doesn't trust it for SSO email
            // matching or reverse-share invites in the meantime.
            $table->boolean('email_unconfirmed')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['token_version', 'email_unconfirmed']);
        });
    }
};
