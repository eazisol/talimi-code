<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * STUDENT-M-4 / M-5: student-to-student message requests, blocks, reports and
 * view-only material shares. Separate from the provider `conversations` tables
 * on purpose: provider chats keep working exactly as before (no requests).
 * Additive and idempotent; down() is intentionally empty (rollback = backup).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('peer_conversations')) {
            Schema::create('peer_conversations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('initiator_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('recipient_id')->constrained('users')->cascadeOnDelete();
                $table->string('status', 16)->default('pending'); // pending|accepted|declined|blocked
                // Set SERVER-SIDE only, when the request came from an anonymous post/comment.
                $table->boolean('recipient_anonymous')->default(false);
                $table->timestamp('identity_revealed_at')->nullable();
                $table->string('source_type', 16)->nullable(); // username|post|comment
                $table->unsignedBigInteger('source_id')->nullable();
                $table->timestamp('last_message_at')->nullable();
                $table->timestamps();
                $table->unique(['initiator_id', 'recipient_id']);
                $table->index(['recipient_id', 'status']);
            });
        }
        if (! Schema::hasTable('peer_messages')) {
            Schema::create('peer_messages', function (Blueprint $table) {
                $table->id();
                $table->foreignId('peer_conversation_id')->constrained()->cascadeOnDelete();
                $table->foreignId('sender_id')->constrained('users')->cascadeOnDelete();
                $table->text('body')->nullable();
                $table->string('card_type', 16)->nullable(); // 'summary' for a shared-material card
                $table->unsignedBigInteger('card_id')->nullable();
                $table->timestamp('read_at')->nullable();
                $table->timestamps();
                $table->index(['peer_conversation_id', 'id']);
            });
        }
        if (! Schema::hasTable('user_blocks')) {
            Schema::create('user_blocks', function (Blueprint $table) {
                $table->id();
                $table->foreignId('blocker_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('blocked_id')->constrained('users')->cascadeOnDelete();
                $table->timestamps();
                $table->unique(['blocker_id', 'blocked_id']);
            });
        }
        if (! Schema::hasTable('peer_reports')) {
            Schema::create('peer_reports', function (Blueprint $table) {
                $table->id();
                $table->foreignId('peer_conversation_id')->constrained()->cascadeOnDelete();
                $table->foreignId('reporter_id')->constrained('users')->cascadeOnDelete();
                $table->string('reason', 500)->nullable();
                $table->string('status', 16)->default('open');
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('material_shares')) {
            Schema::create('material_shares', function (Blueprint $table) {
                $table->id();
                $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('recipient_id')->constrained('users')->cascadeOnDelete();
                $table->string('item_type', 16); // summary (other material types follow)
                $table->unsignedBigInteger('item_id');
                $table->string('status', 16)->default('active'); // pending|active|revoked
                $table->timestamps();
                $table->unique(['owner_id', 'recipient_id', 'item_type', 'item_id']);
                $table->index(['recipient_id', 'status']);
            });
        }
        if (! Schema::hasColumn('users', 'accept_message_requests')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('accept_message_requests')->default(true);
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty.
    }
};
