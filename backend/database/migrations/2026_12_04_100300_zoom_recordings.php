<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Recording consent and state live on the meeting. A recording is private by default: only the provider sees it until
        // they share it, and sharing can be revoked. Zoom file URLs/tokens are never stored: files are streamed through Talimi.
        Schema::table('zoom_meetings', function (Blueprint $table) {
            $table->string('recording_consent', 12)->default('none');   // none | requested | granted | denied | withdrawn
            $table->timestamp('recording_requested_at')->nullable();
            $table->timestamp('recording_consent_at')->nullable();
            $table->string('recording_status', 20)->default('none');    // none|awaiting_consent|consented|recording|processing|available|blocked|removed|failed
            $table->timestamp('recording_shared_at')->nullable();
            $table->timestamp('recording_revoked_at')->nullable();
            $table->boolean('recording_external_share')->default(false); // Zoom itself has a share link on this recording
        });

        Schema::create('zoom_recordings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('zoom_meeting_id')->constrained('zoom_meetings')->cascadeOnDelete();
            $table->string('zoom_file_id', 80);
            $table->string('recording_type', 60)->nullable();
            $table->string('file_type', 16)->nullable();                // MP4 | M4A | TRANSCRIPT | CHAT | ...
            $table->unsignedBigInteger('file_size')->nullable();
            $table->timestamp('recorded_at')->nullable();
            $table->string('status', 12)->default('available');         // available | removed
            $table->timestamps();
            $table->unique(['zoom_meeting_id', 'zoom_file_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zoom_recordings');
        Schema::table('zoom_meetings', function (Blueprint $table) {
            $table->dropColumn(['recording_consent', 'recording_requested_at', 'recording_consent_at', 'recording_status', 'recording_shared_at', 'recording_revoked_at', 'recording_external_share']);
        });
    }
};
