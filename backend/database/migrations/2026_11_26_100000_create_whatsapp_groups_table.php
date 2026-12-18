<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Batch 9 / CM-B9 — WhatsApp groups discovered via Green API listChats.
 *
 * A group is not usable until an admin explicitly approves it via group_course_approvals.
 * Unknown groups have their incoming webhooks rejected (see WhatsAppWebhookController).
 *
 * History note: Green API's getChatHistory endpoint returns a bounded window only
 * (typically the last 1 000 messages per chat). Pre-integration archive is unavailable;
 * the platform NEVER promises unlimited history retrieval.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_groups', function (Blueprint $table) {
            $table->id();

            // Green API identifies chats by a JID such as "12345678901-1234567890@g.us"
            $table->string('chat_id')->unique()->comment('Green API JID e.g. 123@g.us');
            $table->string('name')->comment('Group subject from Green API listChats');
            $table->unsignedBigInteger('member_count')->default(0);

            // admin_approved: false = webhook messages are rejected; true = ingested
            $table->boolean('admin_approved')->default(false)->index();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('approved_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            // Soft-disable without deleting history
            $table->boolean('active')->default(true)->index();

            // Green API instance that owns this group (supports multi-instance)
            $table->string('instance_id')->nullable()->index();

            // Metadata snapshot from last listChats sync
            $table->json('meta')->nullable()->comment('Raw snapshot from Green API, never queried');

            $table->timestamps();
            $table->softDeletes();

            $table->index(['active', 'admin_approved']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_groups');
    }
};
