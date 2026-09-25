<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lectures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->foreignId('course_id')->constrained()->onDelete('cascade');
            $table->foreignId('book_id')->nullable()->constrained()->onDelete('set null');
            $table->string('title');
            $table->integer('lecture_no');
            $table->enum('language', ['auto', 'en', 'he', 'ar', 'fr', 'es'])->default('auto');
            $table->boolean('use_course_context')->default(true);
            $table->string('audio_path');
            $table->string('audio_mime');
            $table->bigInteger('audio_size');
            $table->integer('duration_seconds')->nullable();
            $table->enum('status', ['uploaded', 'queued', 'transcribing', 'summarizing', 'ready', 'failed'])->default('uploaded');
            $table->text('failure_reason')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lectures');
    }
};
