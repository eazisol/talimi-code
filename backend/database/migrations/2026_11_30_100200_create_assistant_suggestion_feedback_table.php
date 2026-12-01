<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Feedback loop of the proactive assistant: what the student accepted or dismissed. Private to the student; never shared with providers.
        Schema::create('assistant_suggestion_feedback', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('suggestion_type', 40); // study_plan | break | wellbeing_tips | provider
            $table->string('action', 12); // accepted | dismissed
            $table->timestamps();
            $table->index(['user_id', 'suggestion_type', 'created_at'], 'asf_user_type_created');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_suggestion_feedback');
    }
};
