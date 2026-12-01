<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Each student decides how often the assistant brings up study reminders and professional recommendations (client
        // decision 2026-12-01). NULL keeps the existing behaviour; 'off' disables; otherwise the card is not shown again until
        // that period has passed since the student last responded to it.
        Schema::table('assistant_recommendation_preferences', function (Blueprint $table) {
            $table->string('reminder_frequency', 10)->nullable();
            $table->string('recommendation_frequency', 10)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('assistant_recommendation_preferences', function (Blueprint $table) {
            $table->dropColumn(['reminder_frequency', 'recommendation_frequency']);
        });
    }
};
