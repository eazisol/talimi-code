<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Batch 9 / CM-B9 — admin-managed approval linking a WhatsApp group to a Talimi course.
 *
 * Without an active approval row, messages from that group are stored but NOT surfaced
 * to students. This provides the gating layer: admin controls which groups are visible.
 *
 * A single group can be linked to multiple courses (one approval row per pairing).
 * Revoking an approval (status → revoked) hides the group from that course's students
 * without deleting ingested messages.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('group_course_approvals', function (Blueprint $table) {
            $table->id();

            $table->foreignId('whatsapp_group_id')
                ->constrained('whatsapp_groups')
                ->cascadeOnDelete();

            $table->foreignId('course_id')
                ->constrained('courses')
                ->cascadeOnDelete();

            // status: active | revoked
            $table->string('status', 32)->default('active')->index();

            $table->foreignId('approved_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->foreignId('revoked_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamp('approved_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->text('admin_note')->nullable();

            $table->timestamps();

            // A group+course pair can have at most one active approval
            $table->unique(['whatsapp_group_id', 'course_id'], 'gca_unique_pair');
            $table->index(['course_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('group_course_approvals');
    }
};
