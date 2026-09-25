<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Removing a recording archives it instead of destroying the row: the audio,
     * the transcript and any usage history stay recoverable, while the lecture
     * disappears from every list the student sees.
     */
    public function up(): void
    {
        Schema::table('lectures', function (Blueprint $table) {
            $table->timestamp('archived_at')->nullable()->index()->after('heartbeat_at');
        });
    }

    public function down(): void
    {
        Schema::table('lectures', function (Blueprint $table) {
            $table->dropColumn('archived_at');
        });
    }
};
