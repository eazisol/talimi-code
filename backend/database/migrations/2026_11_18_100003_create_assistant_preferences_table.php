<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Batch 9 / G5–G6 — per-user assistant privacy and wellbeing consent flags.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('personal_context_enabled')->default(true);
            $table->boolean('wellbeing_suggestions_enabled')->default(false);
            $table->timestamp('wellbeing_consented_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_preferences');
    }
};
