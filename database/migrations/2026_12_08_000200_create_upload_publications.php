<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('upload_publications', function (Blueprint $table) {
            $table->string('id', 32)->primary();
            // Deliberately no user/share FK: recovery must survive deletion of either.
            $table->unsignedBigInteger('user_id')->index();
            $table->string('state', 16)->index();
            $table->longText('plan');
            $table->boolean('directory_owned')->default(false);
            $table->unsignedBigInteger('share_id')->nullable();
            $table->timestamps();
        });
        Schema::create('upload_publication_uploads', function (Blueprint $table) {
            $table->string('upload_id', 128)->primary();
            $table->string('publication_id', 32)->index();
            $table->foreign('publication_id')->references('id')->on('upload_publications')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        // Never discard recovery metadata while any filesystem transaction exists.
        if (\Illuminate\Support\Facades\DB::table('upload_publications')->exists()) {
            throw new \RuntimeException('Recover outstanding upload publications before rolling back this migration.');
        }
        Schema::dropIfExists('upload_publication_uploads');
        Schema::dropIfExists('upload_publications');
    }
};
