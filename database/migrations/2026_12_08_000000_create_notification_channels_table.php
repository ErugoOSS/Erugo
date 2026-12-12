<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Places that events (share created, share downloaded and so on) are
     * sent to over HTTP: a webhook, ntfy, Gotify, Discord or Slack.
     *
     * A channel with no user_id belongs to the whole server and only admins
     * manage it. config is stored encrypted, since it holds tokens, signing
     * secrets and URLs that are secrets in themselves.
     */
    public function up(): void
    {
        Schema::create('notification_channels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->onDelete('cascade');
            $table->string('name');
            $table->string('type', 32);
            $table->text('config');
            $table->text('events');
            $table->boolean('enabled')->default(true);
            $table->string('last_status', 16)->nullable();
            $table->string('last_error')->nullable();
            $table->timestamp('last_sent_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_channels');
    }
};
