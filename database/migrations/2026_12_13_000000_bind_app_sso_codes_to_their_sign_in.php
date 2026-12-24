<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // An app SSO sign-in keeps the provider's code on the server and gives the
    // app a code of its own (ExternalAuthController::redirectToApp), and may
    // carry a PKCE challenge (App\Support\AppPkce).
    public function up(): void
    {
        Schema::table('app_auth_states', function (Blueprint $table) {
            $table->string('code_challenge', 43)->nullable();
            $table->string('app_code_hash', 64)->nullable();
            $table->text('provider_code')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('app_auth_states', function (Blueprint $table) {
            $table->dropColumn(['code_challenge', 'app_code_hash', 'provider_code']);
        });
    }
};
