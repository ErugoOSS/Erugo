<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // False while the password is a random one Erugo wrote (accounts
            // made by SSO or by an admin, guests, forced resets), so the user
            // can't sign in with it. The password column is never empty, so
            // it can't answer that question (issue #344).
            $table->boolean('password_set')->default(true);
        });

        // Existing accounts: there is no record of who chose their password.
        // An account whose first provider link was made as the account was
        // created came from SSO, and token_version goes up on every password
        // change, so 0 means it hasn't been reset since that column arrived.
        // A wrong guess only means "reset your password before unlinking".
        $ids = [];
        $links = DB::table('user_auth_provider')
            ->join('users', 'users.id', '=', 'user_auth_provider.user_id')
            ->where('users.token_version', 0)
            ->whereNotNull('users.created_at')
            ->whereNotNull('user_auth_provider.created_at')
            ->select('users.id', 'users.created_at as user_created', 'user_auth_provider.created_at as link_created')
            ->get();
        foreach ($links as $link) {
            if (abs(strtotime($link->link_created) - strtotime($link->user_created)) <= 60) {
                $ids[$link->id] = true;
            }
        }
        foreach (array_chunk(array_keys($ids), 500) as $chunk) {
            DB::table('users')->whereIn('id', $chunk)->update(['password_set' => false]);
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('password_set');
        });
    }
};
