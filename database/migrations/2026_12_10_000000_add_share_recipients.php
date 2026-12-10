<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The people a share was sent to. Until now they were only emailed once;
     * a share whose require_email flag is on can only be downloaded by them
     * (issue #374).
     */
    public function up(): void
    {
        Schema::create('share_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('share_id')->constrained()->cascadeOnDelete();
            $table->string('email');
            $table->string('name')->nullable();
            $table->timestamps();

            $table->unique(['share_id', 'email']);
        });

        // The email with the code a recipient types in to prove the address.
        DB::table('settings')->insertOrIgnore([
            'key' => 'email_subject_shareAccessCodeMail.twig',
            'value' => 'Your code to download the files',
            'previous_value' => null,
            'group' => 'system.emails.subjects',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('share_recipients');
        DB::table('settings')->where('key', 'email_subject_shareAccessCodeMail.twig')->delete();
    }
};
