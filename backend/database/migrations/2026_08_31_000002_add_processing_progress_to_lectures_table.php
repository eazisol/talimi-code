<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lectures', function (Blueprint $table) {
            // Status alone cannot tell "a worker is transcribing right now" from
            // "a worker died mid-transcription an hour ago". The heartbeat can.
            $table->unsignedTinyInteger('progress')->default(0)->after('failure_reason');
            $table->string('progress_stage')->nullable()->after('progress');
            $table->timestamp('processing_started_at')->nullable()->after('progress_stage');
            $table->timestamp('heartbeat_at')->nullable()->after('processing_started_at');
        });
    }

    public function down(): void
    {
        Schema::table('lectures', function (Blueprint $table) {
            $table->dropColumn(['progress', 'progress_stage', 'processing_started_at', 'heartbeat_at']);
        });
    }
};
