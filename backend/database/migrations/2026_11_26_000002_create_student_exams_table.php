<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Batch 7 — student exams / tests.
 * CM-B7-10 (link reminders to exams), CM-B7-11 (progress panel: upcoming exams).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_exams', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->timestamp('exam_at');
            // Soft course reference — not a FK so it survives course deletion gracefully.
            $table->unsignedBigInteger('course_id')->nullable();
            $table->string('status', 32)->default('upcoming'); // upcoming | completed | cancelled
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'exam_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_exams');
    }
};
