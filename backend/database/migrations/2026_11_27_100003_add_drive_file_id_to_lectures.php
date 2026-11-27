<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Google Drive import (#62): remembers which Drive file a lecture came from so the same file is not imported twice. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lectures', function (Blueprint $table) {
            $table->string('drive_file_id', 128)->nullable()->after('audio_sha256');
            $table->index(['user_id', 'drive_file_id']);
        });
    }

    public function down(): void
    {
        Schema::table('lectures', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'drive_file_id']);
            $table->dropColumn('drive_file_id');
        });
    }
};
