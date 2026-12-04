<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Verified Zoom webhook deliveries. Only requests with a valid signature and timestamp are stored (an attacker cannot fill
        // this table). `dedup_key` makes a replayed or re-delivered event a no-op. The payload keeps only what the handlers need:
        // download tokens and any URL are removed before storing.
        Schema::create('zoom_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('dedup_key', 64)->unique();
            $table->string('event', 60);
            $table->unsignedBigInteger('event_ts')->nullable();      // Zoom's event timestamp (ms)
            $table->string('zoom_meeting_id', 32)->nullable()->index();
            $table->string('zoom_uuid', 80)->nullable();
            $table->boolean('signature_valid')->default(true);
            $table->string('status', 12)->default('received');        // received | processed | ignored | failed
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('error', 190)->nullable();
            $table->json('payload')->nullable();
            $table->timestamp('received_at')->useCurrent();
            $table->timestamp('processed_at')->nullable();
            $table->index(['status', 'received_at']);
        });

        // Who joined a meeting, as Zoom reports it. Used only to decide whether a meeting was really held.
        Schema::create('zoom_meeting_participants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('zoom_meeting_id')->constrained('zoom_meetings')->cascadeOnDelete();
            $table->string('participant_key', 120);                  // participant_uuid, else user_id, else name
            $table->boolean('is_host')->default(false);
            $table->timestamp('joined_at')->nullable();
            $table->timestamp('left_at')->nullable();
            $table->timestamps();
            $table->unique(['zoom_meeting_id', 'participant_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zoom_meeting_participants');
        Schema::dropIfExists('zoom_webhook_events');
    }
};
