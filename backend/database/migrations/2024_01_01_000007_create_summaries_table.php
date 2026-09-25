<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('summaries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lecture_id')->unique()->constrained()->onDelete('cascade');
            $table->string('title');
            $table->longText('content_markdown');
            $table->longText('transcript')->nullable();
            $table->string('language');
            $table->integer('tokens_used')->nullable();
            $table->string('model');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('summaries');
    }
};
