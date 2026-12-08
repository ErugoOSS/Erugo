<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('files', function (Blueprint $table) {
            $table->string('antivirus_state', 24)->nullable();
            $table->string('antivirus_signature', 64)->nullable();
            $table->timestamp('antivirus_retry_at')->nullable();
            $table->index(['antivirus_state', 'antivirus_retry_at'], 'files_antivirus_pending');
        });
        Schema::table('upload_sessions', function (Blueprint $table) {
            $table->unsignedBigInteger('server_upload_rate')->nullable();
        });
    }
    public function down(): void {
        Schema::table('upload_sessions', function (Blueprint $table) {
            $table->dropColumn('server_upload_rate');
        });
        Schema::table('files', function (Blueprint $table) {
            $table->dropIndex('files_antivirus_pending');
            $table->dropColumn(['antivirus_state', 'antivirus_signature', 'antivirus_retry_at']);
        });
    }
};
