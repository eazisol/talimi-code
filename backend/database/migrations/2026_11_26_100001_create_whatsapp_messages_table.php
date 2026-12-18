<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Batch 9 / CM-B9 — individual messages ingested from approved WhatsApp groups.
 *
 * Idempotency: (whatsapp_group_id, green_api_message_id) is UNIQUE so the
 * webhook handler can retry safely without double-inserting.
 *
 * History: only messages received after integration is live are stored here.
 * Pre-credential archive is NOT available via the API.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_messages', function (Blueprint $table) {
            $table->id();

            $table->foreignId('whatsapp_group_id')
                ->constrained('whatsapp_groups')
                ->cascadeOnDelete();

            // Green API message ID — used for deduplication
            $table->string('green_api_message_id');

            // Sender JID (phone@c.us) — never stored as a user FK to avoid
            // implicit PII linkage; matching is done on the fly via phone normalisation
            $table->string('sender_jid')->nullable();

            $table->text('body')->nullable();
            $table->string('type', 32)->default('text')
                ->comment('text | image | document | audio | video | sticker | unknown');

            // Timestamp reported by Green API (Unix seconds → stored as UTC)
            $table->timestamp('sent_at')->nullable()->index();

            // AI-generated digest that may reference this message
            $table->foreignId('summary_id')->nullable()->constrained('summaries')->nullOnDelete();

            // Raw payload for debugging — never exposed to students/frontend
            $table->json('raw_payload')->nullable();

            $table->timestamps();

            // Idempotency constraint
            $table->unique(['whatsapp_group_id', 'green_api_message_id'], 'wa_msg_dedup');

            $table->index(['whatsapp_group_id', 'sent_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_messages');
    }
};
