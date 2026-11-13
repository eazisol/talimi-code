<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Deleting a course used to cascade to its lectures (and their summaries), although
     * the UI promises they are "kept but unassigned". The column becomes nullable and
     * the foreign key SET NULL, so lectures and summaries survive without a course.
     * No data is changed.
     */
    public function up(): void
    {
        Schema::table('lectures', function (Blueprint $table) {
            $table->dropForeign(['course_id']);
        });

        Schema::table('lectures', function (Blueprint $table) {
            $table->unsignedBigInteger('course_id')->nullable()->change();
            $table->foreign('course_id')->references('id')->on('courses')->nullOnDelete();
        });
    }

    /**
     * Intentionally a no-op: restoring NOT NULL + CASCADE could fail on (or destroy)
     * lectures that are already unassigned, so the relaxed schema stays in place.
     */
    public function down(): void
    {
        //
    }
};
