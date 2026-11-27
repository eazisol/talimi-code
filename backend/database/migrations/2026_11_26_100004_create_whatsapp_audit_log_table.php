<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Batch 9 / CM-B9 — append-only audit log for WhatsApp integration events.
 *
 * Records: webhook receipt, group approval/revocation, sync job runs, summary generation.
 * Never edited; grows only via insert. Admin-only readable via the API.
 *
 * action examples:
 *   webhook_received | webhook_duplicate | webhook_rejected_unknown_group
 *   group_approved   | group_revoked     | group_synced
 *   summary_generated| summary_skipped_no_ai
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_audit_log', function (Blueprint $table) {
            $table->id();

            $table->string('action', 64)->index();

            // Nullable FKs — the referenced row may be deleted later
            $table->foreignId('whatsapp_group_id')->nullable()->constrained('whatsapp_groups')->nullOnDelete();
            $table->foreignId('whatsapp_message_id')->nullable()->constrained('whatsapp_messages')->nullOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete()
                ->comment('Admin or system user who triggered the action');

            $table->string('detail', 512)->nullable()->comment('Human-readable summary for the audit log UI');
            $table->json('context')->nullable()->comment('Machine-readable context, never logged in plain text');

            // Immutable — no updated_at
            $table->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_audit_log');
    }
};
