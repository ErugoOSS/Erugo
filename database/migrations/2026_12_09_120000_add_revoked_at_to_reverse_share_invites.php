<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEX = 'reverse_share_invites_sender_list_index';

    /**
     * revoked_at: when the sender withdrew the invite, null for every invite
     * before this. The index serves the sender's list, newest first; SQLite
     * and Postgres don't index the user_id foreign key on their own.
     */
    public function up(): void
    {
        Schema::table('reverse_share_invites', function (Blueprint $table) {
            $table->timestamp('revoked_at')->nullable();
            $table->index(['user_id', 'created_at'], self::INDEX);
        });
    }

    public function down(): void
    {
        Schema::table('reverse_share_invites', function (Blueprint $table) {
            $table->dropIndex(self::INDEX);
            $table->dropColumn('revoked_at');
        });
    }
};
