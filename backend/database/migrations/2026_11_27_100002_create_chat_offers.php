<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Provider offers inside a conversation (client decision 2026-11-27):
 *  - kind "booking": a structured booking offer with real, bookable slots; accepting it books through the normal booking system;
 *  - kind "payment": a request for payment for continued consultation. NO payment is ever processed here and nothing is ever
 *    marked paid by this feature: the statuses stop at "accepted" until a verified payment provider exists (gateway, currency,
 *    commission, tax and refund rules are pending with the client).
 * Every state change is recorded in chat_offer_events (audit history).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->foreignId('recipient_id')->constrained('users')->cascadeOnDelete();
            $table->string('kind', 16);                    // booking | payment
            $table->string('status', 16)->default('pending'); // pending | accepted | declined | cancelled | expired
            $table->string('title', 160)->nullable();
            $table->text('description')->nullable();
            $table->string('session_type', 8)->nullable(); // zoom | chat (booking)
            $table->unsignedSmallInteger('duration_minutes')->nullable();
            $table->unsignedInteger('price_cents')->nullable(); // booking: the provider's existing price; payment: the requested amount
            $table->string('currency', 3)->nullable();     // NOT decided with the client: stays empty
            $table->json('slots')->nullable();             // booking: ["2026-12-03 10:00", ...] in the provider's timezone
            $table->string('timezone', 64)->nullable();
            $table->string('selected_slot', 20)->nullable();
            $table->foreignId('session_id')->nullable()->constrained('mentor_sessions')->nullOnDelete();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->string('idempotency_key', 64)->nullable();
            $table->timestamps();

            $table->unique(['created_by', 'idempotency_key']);
            $table->index(['conversation_id', 'status']);
        });

        Schema::create('chat_offer_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chat_offer_id')->constrained('chat_offers')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 24);                  // created | accepted | declined | cancelled | expired
            $table->string('from_status', 16)->nullable();
            $table->string('to_status', 16)->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::table('conversation_messages', function (Blueprint $table) {
            $table->foreignId('chat_offer_id')->nullable()->after('body')->constrained('chat_offers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('conversation_messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('chat_offer_id');
        });
        Schema::dropIfExists('chat_offer_events');
        Schema::dropIfExists('chat_offers');
    }
};
