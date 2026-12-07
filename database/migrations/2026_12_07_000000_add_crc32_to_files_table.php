<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shares are no longer zipped when they are uploaded. The zip is written as
 * it is downloaded, and a file's CRC32 is the one thing a zip needs that
 * can't be read off the disk in an instant, so it is kept here. Null until
 * it has been worked out.
 *
 * Nothing waits for a zip any more either, so shares left at "pending" or
 * "failed" by the old zip job become "ready".
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('files', 'crc32')) {
            Schema::table('files', function (Blueprint $table) {
                // A CRC32 is unsigned 32-bit, which doesn't fit a signed
                // integer column on Postgres.
                $table->bigInteger('crc32')->nullable();
            });
        }

        DB::table('shares')->whereIn('status', ['pending', 'failed'])->update(['status' => 'ready']);
    }

    public function down(): void
    {
        Schema::table('files', function (Blueprint $table) {
            $table->dropColumn('crc32');
        });
    }
};
