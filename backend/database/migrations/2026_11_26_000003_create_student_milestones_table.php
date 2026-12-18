<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Batch 7 — student milestones.
 * CM-B7-10 (link reminders to milestones), CM-B7-11 (progress panel), CM-B7-12 (auto-generate).
 *
 * Milestones are factual: they are only created when real progress happens (goal reaches target,
 * or a student manually logs one). Never fabricated.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_milestones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->timestamp('achieved_at');
            // Polymorphic source: which goal / assignment triggered this milestone.
            $table->string('source_type')->nullable(); // e.g. App\Models\StudentGoal
            $table->unsignedBigInteger('source_id')->nullable();
            $table->text('notes')->nullable();
            // Prevent duplicate auto-milestones for the same source event.
            $table->boolean('auto_generated')->default(false);
            $table->timestamps();

            $table->index(['user_id', 'achieved_at']);
            $table->index(['source_type', 'source_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_milestones');
    }
};
