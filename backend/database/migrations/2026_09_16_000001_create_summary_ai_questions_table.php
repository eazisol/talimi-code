<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every "Ask AI" exchange on a summary, kept per student so the answers can
     * be read again later instead of being lost when the dialog closes.
     */
    public function up(): void
    {
        Schema::create('summary_ai_questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('summary_id')->constrained()->cascadeOnDelete();
            $table->text('question');
            $table->text('selection')->nullable();
            $table->text('answer');
            $table->timestamps();

            $table->index(['summary_id', 'user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('summary_ai_questions');
    }
};
