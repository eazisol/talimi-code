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
        // Every step is guarded so the migration can be re-run after `migrate:rollback`
        // (or after a partially applied run) without failing on an object that already
        // exists or is already gone.
        if (! Schema::hasColumn('mentor_sessions', 'slot_lock')) {
            Schema::table('mentor_sessions', function (Blueprint $table) {
                $table->string('slot_lock', 32)->nullable()->after('scheduled_at');
            });
        }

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

        if (! Schema::hasIndex('mentor_sessions', 'mentor_live_slot_unique')) {
            Schema::table('mentor_sessions', function (Blueprint $table) {
                $table->unique(['mentor_profile_id', 'slot_lock'], 'mentor_live_slot_unique');
            });
        }

        // The new unique index is created first so MySQL always has an index for the
        // mentor_profile_id foreign key while the old one is dropped.
        if (Schema::hasIndex('mentor_sessions', 'mentor_slot_unique')) {
            Schema::table('mentor_sessions', function (Blueprint $table) {
                $table->dropUnique('mentor_slot_unique');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('mentor_sessions', 'mentor_live_slot_unique')) {
            Schema::table('mentor_sessions', function (Blueprint $table) {
                $table->dropUnique('mentor_live_slot_unique');
            });
        }
        if (Schema::hasColumn('mentor_sessions', 'slot_lock')) {
            Schema::table('mentor_sessions', function (Blueprint $table) {
                $table->dropColumn('slot_lock');
            });
        }

        // Restore the old (mentor_profile_id, scheduled_at) unique index ONLY when the data
        // still satisfies it. Once a cancelled slot has been re-booked there are two rows for
        // the same slot and the index cannot exist; in that case it is left out on purpose
        // (the plain index on the same columns remains) and nothing is lost.
        $duplicates = DB::table('mentor_sessions')
            ->select('mentor_profile_id', 'scheduled_at')
            ->groupBy('mentor_profile_id', 'scheduled_at')
            ->havingRaw('count(*) > 1')
            ->exists();
        if (! $duplicates && ! Schema::hasIndex('mentor_sessions', 'mentor_slot_unique')) {
            Schema::table('mentor_sessions', function (Blueprint $table) {
                $table->unique(['mentor_profile_id', 'scheduled_at'], 'mentor_slot_unique');
            });
        }
    }
};
