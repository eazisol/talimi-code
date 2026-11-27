<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Batch 7 — reminder description + internal calendar event link.
 * CM-B7-01 (description), CM-B7-07 (add-to-calendar).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('student_reminders', function (Blueprint $table) {
            // Optional longer note for a reminder (CM-B7-01).
            $table->text('description')->nullable()->after('title');
            // Links to a calendar_events row when the student chose "Add to calendar" (CM-B7-07).
            // Stored as a plain integer (not a FK) to decouple migration order and allow
            // soft-delete of the reminder without a cascade concern.
            $table->unsignedBigInteger('calendar_event_id')->nullable()->after('channel');
        });
    }

    public function down(): void
    {
        Schema::table('student_reminders', function (Blueprint $table) {
            $table->dropColumn(['description', 'calendar_event_id']);
        });
    }
};
