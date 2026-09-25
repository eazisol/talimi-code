<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One Google event per (session, viewer): the student and the mentor each
        // get the booking on their own calendar, so the link cannot live on the session.
        Schema::create('calendar_event_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mentor_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('google_calendar_id')->default('primary');
            $table->string('google_event_id');
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['mentor_session_id', 'user_id'], 'calendar_link_unique');
            $table->index('user_id');
        });

        // Cache of the user's own Google events inside the sync window, used to
        // stop students booking over times the mentor is already busy.
        Schema::create('calendar_busy_blocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('google_event_id');
            $table->string('summary')->nullable();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->boolean('is_all_day')->default(false);
            $table->timestamps();

            $table->unique(['user_id', 'google_event_id'], 'calendar_busy_unique');
            $table->index(['user_id', 'starts_at', 'ends_at']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('google_calendar_synced_at')->nullable()->after('google_scopes');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_busy_blocks');
        Schema::dropIfExists('calendar_event_links');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('google_calendar_synced_at');
        });
    }
};
