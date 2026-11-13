<?php

namespace Tests\Feature;

use App\Models\MentorProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The slot_lock migration used to fail when re-run after a rollback (its down() never
 * restored the old index, so up() then tried to drop a missing one). Both directions must
 * now be repeatable and keep every row.
 */
class B5InfraMigrationRerunTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): object
    {
        return require database_path('migrations/2026_11_06_130000_add_slot_lock_to_mentor_sessions.php');
    }

    private function seedSession(MentorProfile $profile, User $user, string $status, string $at, ?string $lock = null): int
    {
        return DB::table('mentor_sessions')->insertGetId([
            'mentor_profile_id' => $profile->id,
            'mentor_id' => $user->id,
            'student_id' => $user->id,
            'status' => $status,
            'scheduled_at' => $at,
            'slot_lock' => $lock,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function profile(): array
    {
        $user = User::factory()->create(['role' => 'mentor']);
        $profile = MentorProfile::create(['user_id' => $user->id, 'slug' => 'm-'.$user->id]);

        return [$profile, $user];
    }

    public function test_down_then_up_keeps_rows_and_recomputes_the_lock(): void
    {
        [$profile, $user] = $this->profile();
        $this->seedSession($profile, $user, 'pending', '2026-12-01 10:00:00', '2026-12-01 10:00:00');
        $this->seedSession($profile, $user, 'cancelled', '2026-12-01 11:00:00');

        $m = $this->migration();
        $m->down();

        $this->assertFalse(Schema::hasColumn('mentor_sessions', 'slot_lock'));
        $this->assertTrue(Schema::hasIndex('mentor_sessions', 'mentor_slot_unique'), 'old index restored when data allows');
        $this->assertSame(2, DB::table('mentor_sessions')->count());

        $m->up();

        $this->assertSame(2, DB::table('mentor_sessions')->count());
        $this->assertFalse(Schema::hasIndex('mentor_sessions', 'mentor_slot_unique'));
        $this->assertTrue(Schema::hasIndex('mentor_sessions', 'mentor_live_slot_unique'));
        $this->assertSame(
            ['2026-12-01 10:00:00', null],
            DB::table('mentor_sessions')->orderBy('id')->pluck('slot_lock')->all(),
        );
    }

    public function test_down_with_a_rebooked_slot_succeeds_and_loses_nothing(): void
    {
        [$profile, $user] = $this->profile();
        $this->seedSession($profile, $user, 'cancelled', '2026-12-01 10:00:00');
        $this->seedSession($profile, $user, 'upcoming', '2026-12-01 10:00:00', '2026-12-01 10:00:00');

        $m = $this->migration();
        $m->down();

        $this->assertSame(2, DB::table('mentor_sessions')->count());
        $this->assertFalse(Schema::hasIndex('mentor_sessions', 'mentor_slot_unique'), 'cannot exist with duplicates');

        $m->up();
        $this->assertSame(2, DB::table('mentor_sessions')->count());
        $this->assertSame(1, DB::table('mentor_sessions')->whereNotNull('slot_lock')->count());
    }

    public function test_up_is_idempotent(): void
    {
        $m = $this->migration();
        $m->up();

        $this->assertTrue(Schema::hasColumn('mentor_sessions', 'slot_lock'));
        $this->assertTrue(Schema::hasIndex('mentor_sessions', 'mentor_live_slot_unique'));
    }
}
