<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The same name and tables as the two-factor migration in erugo-security
 * (https://github.com/moutonnoireu/erugo-security), so a server moving from erugo-security to Erugo
 * sees it as already run and keeps its users' authenticator apps, passkeys and
 * recovery codes. Don't rename it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'totp_secret') && Schema::hasTable('user_passkeys')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            // Authenticator app secret, encrypted with APP_KEY by the model cast.
            $table->text('totp_secret')->nullable();
            $table->timestamp('totp_enabled_at')->nullable();
            // The last 30-second step a code was accepted for. A code for that
            // step or an earlier one is refused, so a code can't be used twice.
            $table->unsignedBigInteger('totp_last_timestep')->nullable();
            // JSON list of SHA-256 hashes of the unused recovery codes,
            // encrypted by the model cast.
            $table->text('two_factor_recovery_codes')->nullable();
        });

        Schema::create('user_passkeys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name');
            // base64url credential id, to find the key at sign-in.
            $table->string('credential_id', 1024)->unique();
            // The stored WebAuthn credential record (public key, sign counter).
            $table->text('credential_source');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_passkeys');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['totp_secret', 'totp_enabled_at', 'totp_last_timestep', 'two_factor_recovery_codes']);
        });
    }
};
