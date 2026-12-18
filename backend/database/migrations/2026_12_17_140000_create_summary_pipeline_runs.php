<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI summary quality pipeline: one resumable run per lecture. Holds the topic plan and each finished
 * section so a retry only re-sends incomplete stages (no duplicate paid calls). Additive, idempotent,
 * empty down() (rollback = backup).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('summary_pipeline_runs')) {
            Schema::create('summary_pipeline_runs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('lecture_id')->constrained()->cascadeOnDelete();
                $table->string('mode', 12)->default('study');       // review|study|full
                $table->string('prompt_version', 16);
                $table->string('input_hash', 64);                   // transcript + mode + prompt version
                $table->string('status', 16)->default('running');   // running|complete|failed
                $table->json('segments')->nullable();               // stable ids, offsets, text
                $table->json('plan')->nullable();
                $table->json('sections')->nullable();               // topic id => {markdown, hash, attempts, flags}
                $table->json('flags')->nullable();                  // review flags (never silently dropped)
                $table->json('stage_usage')->nullable();            // stage => {calls, tokens}
                $table->unsignedInteger('calls')->default(0);
                $table->unsignedBigInteger('tokens')->default(0);
                $table->string('failure_reason', 500)->nullable();
                $table->timestamps();
                $table->unique('lecture_id');
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty.
    }
};
