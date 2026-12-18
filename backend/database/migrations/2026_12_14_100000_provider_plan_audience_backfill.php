<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Live acceptance finding D-01 (2026-12-14): the seeded "Service provider" plan (code `provider`, "For mentors and tutors") was created before
 * `plans.audience` existed, so it defaulted to `student`: students could buy it and providers could not. Only that one seeded code is
 * corrected, and only while it still has the default; any other plan, and any deliberate admin choice, is left alone. Irreversible on purpose.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('plans', 'audience')) {
            DB::table('plans')->where('code', 'provider')->where('audience', 'student')->update(['audience' => 'provider']);
        }
    }

    public function down(): void
    {
        // intentionally empty
    }
};
