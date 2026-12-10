<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Persistent chunk state for long-recording transcription (additive; existing lectures and AI usage rows are untouched).
 * A chunk is a [start_ms, start_ms + duration_ms) slice of the recording. A chunk the model refuses for exceeding its input-token
 * limit is marked `split` and replaced by two child chunks, so the leaves (status done) always tile the recording in order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lecture_transcript_chunks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lecture_id')->constrained()->cascadeOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('lecture_transcript_chunks')->nullOnDelete();
            $table->unsignedTinyInteger('depth')->default(0);
            $table->unsignedInteger('start_ms');
            $table->unsignedInteger('duration_ms');
            // Audio re-read before start_ms so a word cut by the previous chunk's end is heard whole (removed again when merging).
            $table->unsignedInteger('overlap_ms')->default(0);
            $table->string('status', 16)->default('pending'); // pending | processing | done | split | failed
            $table->unsignedSmallInteger('attempts')->default(0);
            // Submissions whose outcome is unknown (timeout, worker killed mid-request): the provider may already have billed them.
            $table->unsignedSmallInteger('ambiguous_attempts')->default(0);
            $table->boolean('silent')->default(false); // confirmed by FFmpeg (no speech): never sent to the provider, never billed
            $table->decimal('speech_seconds', 9, 3)->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->longText('transcript')->nullable();
            $table->string('model')->nullable();
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->unsignedInteger('thought_tokens')->nullable();
            $table->unsignedInteger('total_tokens')->nullable();
            $table->unsignedBigInteger('ai_request_id')->nullable();
            $table->string('failure_code', 40)->nullable();
            $table->timestamps();

            $table->unique(['lecture_id', 'start_ms', 'duration_ms']);
            $table->index(['lecture_id', 'status']);
        });

        Schema::table('ai_requests', function (Blueprint $table) {
            // Reasoning tokens the provider reported (or total - input - output). NULL = not reported, never 0 by assumption.
            $table->unsignedInteger('thought_tokens')->nullable()->after('output_tokens');
        });
    }

    public function down(): void
    {
        Schema::table('ai_requests', fn (Blueprint $table) => $table->dropColumn('thought_tokens'));
        Schema::dropIfExists('lecture_transcript_chunks');
    }
};
