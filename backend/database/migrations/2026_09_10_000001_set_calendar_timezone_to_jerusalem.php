<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mentor_profiles')) {
            return;
        }

        // UTC was previously used as the profile default even though every
        // displayed slot was intended as an Israel wall-clock time. Repair
        // future bookings made under that default before changing the profiles.
        if (Schema::hasTable('mentor_sessions')) {
            DB::table('mentor_sessions')
                ->where('timezone', 'UTC')
                ->where('scheduled_at', '>=', now()->utc())
                ->orderBy('id')
                ->eachById(function ($session): void {
                    $wallClock = CarbonImmutable::parse($session->scheduled_at, 'UTC');
                    $correctInstant = CarbonImmutable::create(
                        $wallClock->year,
                        $wallClock->month,
                        $wallClock->day,
                        $wallClock->hour,
                        $wallClock->minute,
                        $wallClock->second,
                        'Asia/Jerusalem',
                    )->utc();

                    DB::table('mentor_sessions')->where('id', $session->id)->update([
                        'scheduled_at' => $correctInstant,
                        'timezone' => 'Asia/Jerusalem',
                    ]);
                });
        }

        DB::table('mentor_profiles')->where('timezone', 'UTC')->update([
            'timezone' => 'Asia/Jerusalem',
        ]);

        Schema::table('mentor_profiles', function ($table): void {
            $table->string('timezone', 64)->default('Asia/Jerusalem')->change();
        });

        if (Schema::hasTable('mentor_sessions')) {
            Schema::table('mentor_sessions', function ($table): void {
                $table->string('timezone', 64)->default('Asia/Jerusalem')->change();
            });
        }
    }

    public function down(): void
    {
        Schema::table('mentor_profiles', function ($table): void {
            $table->string('timezone', 64)->default('UTC')->change();
        });

        if (Schema::hasTable('mentor_sessions')) {
            Schema::table('mentor_sessions', function ($table): void {
                $table->string('timezone', 64)->default('UTC')->change();
            });
        }
    }
};