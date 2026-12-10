<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// C-2: a rating can optionally belong to a Zoom meeting started from chat instead of a booked session (off by default, admin setting).
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('session_reviews', 'zoom_meeting_id')) {
            Schema::table('session_reviews', function (Blueprint $t) {
                $t->foreignId('zoom_meeting_id')->nullable()->unique()->constrained('zoom_meetings')->nullOnDelete();
            });
            Schema::table('session_reviews', fn (Blueprint $t) => $t->unsignedBigInteger('mentor_session_id')->nullable()->change());
        }
    }

    public function down(): void
    {
        // Irreversible on purpose: rows may now have no booked session.
    }
};
