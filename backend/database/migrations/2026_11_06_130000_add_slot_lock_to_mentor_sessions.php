<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The original unique (mentor_profile_id, scheduled_at) index also counted
 * cancelled / declined rows, so a freed slot could never be booked again (the
 * insert hit the index and returned a 500). `slot_lock` holds the slot only
 * while a booking is live (pending / upcoming) and is NULL otherwise; NULLs do
 * not collide in a unique index, so dead bookings release the slot while two
 * live bookings of the same slot are still rejected by the database itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mentor_sessions', function (Blueprint $table) {
            $table->string('slot_lock', 32)->nullable()->after('scheduled_at');
        });

        // Backfill: the old unique index guarantees no duplicates among these rows.
        DB::table('mentor_sessions')
            ->whereIn('status', ['pending', 'upcoming'])
            ->orderBy('id')
            ->select(['id', 'scheduled_at'])
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    DB::table('mentor_sessions')->where('id', $row->id)->update([
                        'slot_lock' => \Carbon\CarbonImmutable::parse($row->scheduled_at, 'UTC')->utc()->format('Y-m-d H:i:s'),
                    ]);
                }
            });

        Schema::table('mentor_sessions', function (Blueprint $table) {
            $table->unique(['mentor_profile_id', 'slot_lock'], 'mentor_live_slot_unique');
        });

        Schema::table('mentor_sessions', function (Blueprint $table) {
            $table->dropUnique('mentor_slot_unique');
        });
    }

    public function down(): void
    {
        // Restoring the old index could fail if a slot was re-booked after a
        // cancellation, so only the new column/index are removed when safe.
        Schema::table('mentor_sessions', function (Blueprint $table) {
            $table->dropUnique('mentor_live_slot_unique');
        });
        Schema::table('mentor_sessions', function (Blueprint $table) {
            $table->dropColumn('slot_lock');
        });
    }
};
