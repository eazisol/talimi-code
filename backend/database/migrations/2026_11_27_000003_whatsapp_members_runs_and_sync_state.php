<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp module completion (additive):
 *  - whatsapp_group_members: the ONLY thing that lets a student see a group. An admin authorizes a
 *    specific student for a specific approved group; nothing is inferred from phone numbers or courses.
 *  - whatsapp_summary_runs: one row per summary request (history, status, sanitized error, retry).
 *  - sync state on whatsapp_groups for the admin "synchronization status" view.
 * Depends on 2026_11_26_100000 (whatsapp_groups), users, lectures and summaries.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_group_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('whatsapp_group_id')->constrained('whatsapp_groups')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 16)->default('active'); // active | revoked
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->unique(['whatsapp_group_id', 'user_id'], 'wa_member_unique');
            $table->index(['user_id', 'status'], 'wa_member_user_idx');
        });

        Schema::create('whatsapp_summary_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('whatsapp_group_id')->constrained('whatsapp_groups')->cascadeOnDelete();
            $table->date('from_date');
            $table->date('to_date');
            $table->string('status', 24)->default('queued'); // queued | processing | ready | failed | no_messages
            $table->unsignedInteger('message_count')->default(0);
            $table->foreignId('lecture_id')->nullable()->constrained('lectures')->nullOnDelete();
            $table->foreignId('summary_id')->nullable()->constrained('summaries')->nullOnDelete();
            $table->string('error_code', 40)->nullable();
            $table->string('error_message', 400)->nullable(); // sanitized, never message content
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamps();

            $table->index(['user_id', 'created_at'], 'wa_run_user_idx');
            $table->index(['whatsapp_group_id', 'status'], 'wa_run_group_idx');
        });

        Schema::table('whatsapp_groups', function (Blueprint $table) {
            $table->timestamp('last_message_at')->nullable()->after('meta');
            $table->timestamp('last_sync_at')->nullable()->after('last_message_at');
            $table->string('last_sync_error', 400)->nullable()->after('last_sync_at');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_groups', function (Blueprint $table) {
            $table->dropColumn(['last_message_at', 'last_sync_at', 'last_sync_error']);
        });
        Schema::dropIfExists('whatsapp_summary_runs');
        Schema::dropIfExists('whatsapp_group_members');
    }
};
