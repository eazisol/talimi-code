<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A real Zoom meeting created through the Zoom REST API from a Student/Provider chat. The host start URL is NEVER stored
        // (it is fetched from Zoom when the authorized host presses Start); the join URL is stored encrypted and is only returned
        // by the authorized join endpoint, never inside chat messages or lists.
        Schema::create('zoom_meetings', function (Blueprint $table) {
            $table->id();
            $table->string('public_id', 26)->unique();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('mentor_session_id')->nullable()->constrained('mentor_sessions')->nullOnDelete();
            $table->foreignId('provider_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('student_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->string('kind', 12);                    // instant | scheduled
            $table->string('status', 16)->default('scheduled'); // requested|scheduled|ready|in_progress|completed|cancelled|failed|declined
            $table->string('topic', 200)->nullable();
            $table->timestamp('scheduled_at')->nullable();
            $table->unsignedSmallInteger('duration_minutes')->default(30);
            $table->string('timezone', 64)->default('UTC');
            $table->string('host_email', 190)->nullable();   // the Talimi-managed Zoom host holding this slot
            $table->string('zoom_meeting_id', 32)->nullable()->unique();
            $table->string('zoom_uuid', 80)->nullable();
            $table->string('zoom_host_id', 64)->nullable();
            $table->text('join_url')->nullable();            // encrypted (cast)
            $table->string('idempotency_key', 64)->nullable();
            $table->string('failure_reason', 190)->nullable();
            $table->string('cancel_reason', 300)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->unique(['conversation_id', 'idempotency_key']);
            $table->index(['host_email', 'status', 'scheduled_at']);
            $table->index(['provider_id', 'status', 'scheduled_at']);
            $table->index(['student_id', 'status', 'scheduled_at']);
        });

        // Audit/timeline of one meeting (who did what and when). Never stores Zoom URLs, tokens or host links.
        Schema::create('zoom_meeting_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('zoom_meeting_id')->constrained('zoom_meetings')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 40);
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['zoom_meeting_id', 'id']);
        });

        Schema::table('conversation_messages', function (Blueprint $table) {
            $table->foreignId('zoom_meeting_id')->nullable()->after('chat_offer_id')->constrained('zoom_meetings')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('conversation_messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('zoom_meeting_id');
        });
        Schema::dropIfExists('zoom_meeting_events');
        Schema::dropIfExists('zoom_meetings');
    }
};
