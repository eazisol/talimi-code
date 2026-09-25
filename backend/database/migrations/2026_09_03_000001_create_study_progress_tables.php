<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per user per calendar day. Seconds accumulate as the student
        // reviews cards, submits quizzes and gets lectures summarized; the
        // dashboard derives the streak and the weekly-goal progress from it.
        Schema::create('study_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('activity_date');
            $table->unsignedInteger('seconds')->default(0);
            $table->unsignedInteger('events')->default(0);
            $table->timestamps();

            $table->unique(['user_id', 'activity_date']);
        });

        // The target the student set for a given week (Monday-based). The
        // latest row carries forward into later weeks until it is changed.
        Schema::create('weekly_goals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('week_start');
            $table->unsignedInteger('target_minutes');
            $table->timestamps();

            $table->unique(['user_id', 'week_start']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('weekly_goals');
        Schema::dropIfExists('study_activities');
    }
};
