<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mentor_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mentor_profile_id')->constrained()->cascadeOnDelete();
            $table->foreignId('mentor_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('student_id')->constrained('users')->cascadeOnDelete();
            $table->string('type', 20)->default('zoom');       // zoom | chat
            $table->string('status', 20)->default('pending');  // pending | upcoming | completed | cancelled | declined
            $table->timestamp('scheduled_at');
            $table->unsignedSmallInteger('duration_minutes')->default(30);
            $table->string('timezone', 64)->default('UTC');
            $table->string('topic')->nullable();
            $table->text('note')->nullable();
            $table->string('meeting_url')->nullable();
            $table->unsignedInteger('price_cents')->default(0);
            $table->string('payment_status', 20)->default('unpaid');
            $table->text('cancel_reason')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['mentor_profile_id', 'scheduled_at']);
            $table->index(['student_id', 'scheduled_at']);
            $table->unique(['mentor_profile_id', 'scheduled_at'], 'mentor_slot_unique');
        });

        Schema::create('session_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mentor_session_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('mentor_profile_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedTinyInteger('rating');
            $table->text('comment')->nullable();
            $table->json('tags')->nullable();
            $table->string('status', 20)->default('published'); // published | archived | flagged
            $table->timestamps();

            $table->index(['mentor_profile_id', 'status']);
        });

        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('mentor_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('mentor_profile_id')->nullable()->constrained()->nullOnDelete();
            $table->string('subject')->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->timestamps();

            $table->unique(['student_id', 'mentor_id']);
        });

        Schema::create('conversation_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sender_id')->constrained('users')->cascadeOnDelete();
            $table->text('body');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->index(['conversation_id', 'created_at']);
        });

        Schema::table('flashcards', function (Blueprint $table) {
            $table->unsignedSmallInteger('repetitions')->default(0);
            $table->unsignedSmallInteger('interval_days')->default(0);
            $table->decimal('ease_factor', 4, 2)->default(2.5);
            $table->timestamp('due_at')->nullable()->index();
            $table->timestamp('last_reviewed_at')->nullable();
            $table->unsignedSmallInteger('lapses')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('flashcards', function (Blueprint $table) {
            $table->dropColumn(['repetitions', 'interval_days', 'ease_factor', 'due_at', 'last_reviewed_at', 'lapses']);
        });
        Schema::dropIfExists('conversation_messages');
        Schema::dropIfExists('conversations');
        Schema::dropIfExists('session_reviews');
        Schema::dropIfExists('mentor_sessions');
    }
};
