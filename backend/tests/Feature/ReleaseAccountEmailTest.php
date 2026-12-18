<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\MentorAvailability;
use App\Models\MentorProfile;
use App\Models\MentorSession;
use App\Console\Commands\ReleaseAccountEmail;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** talimi:release-account-email: reversible, staging-only, owner-approved, never deletes. */
class ReleaseAccountEmailTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'api-staging.example.test';

    private const EMAIL = 'admin@talimi.co';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://'.self::HOST]);
    }

    /** @return array{0: int, 1: string} */
    private function run_(array $options): array
    {
        $code = Artisan::call('talimi:release-account-email', ['--staging-host' => self::HOST] + $options);

        return [$code, Artisan::output()];
    }

    private function target(): User
    {
        $user = User::create(['name' => 'Old Test Mentor', 'email' => self::EMAIL, 'password' => 'Old-Passw0rd!', 'role' => 'mentor']);
        $profile = MentorProfile::create([
            'user_id' => $user->id, 'slug' => 'old-test-mentor', 'profession' => 'Tutor',
            'verification_status' => 'approved', 'is_listed' => true, 'timezone' => 'UTC',
        ]);
        MentorAvailability::create(['mentor_profile_id' => $profile->id, 'weekday' => 1, 'start_time' => '09:00', 'end_time' => '10:00', 'slot_minutes' => 60]);

        return $user->fresh();
    }

    private function args(User $u, array $more = []): array
    {
        return ['--user-id' => $u->id, '--expect-email' => $u->email, '--expect-role' => $u->role] + $more;
    }

    private function phrase(User $u): string
    {
        return "I APPROVE RELEASING {$u->email} FROM USER {$u->id} ON ".self::HOST;
    }

    private function snapshot(User $u): array
    {
        return [
            'user' => $u->fresh()->makeVisible('password')->only(['id', 'name', 'role', 'status', 'password', 'email_verified_at']),
            'profile' => MentorProfile::where('user_id', $u->id)->first()->toArray(),
            'availability' => MentorAvailability::count(),
            'users' => User::count(),
        ];
    }

    public function test_it_is_staging_only(): void
    {
        $u = $this->target();
        $this->assertSame(1, Artisan::call('talimi:release-account-email', $this->args($u)));        // no confirmation
        $this->assertSame(1, Artisan::call('talimi:release-account-email', $this->args($u) + ['--staging-host' => 'other.example.test']));
        foreach (['https://api.talimi.co', 'https://talimi.co', 'https://api.example.com'] as $url) {
            config(['app.url' => $url]);
            $host = parse_url($url, PHP_URL_HOST);
            $this->assertSame(1, Artisan::call('talimi:release-account-email', $this->args($u) + ['--staging-host' => $host, '--apply' => true]));
        }
        $this->assertSame(self::EMAIL, $u->fresh()->email);
    }

    public function test_the_default_is_a_read_only_report_with_the_plan_the_approval_phrase_and_the_rollback(): void
    {
        $u = $this->target();
        $before = $this->snapshot($u);

        [$code, $out] = $this->run_($this->args($u));

        $this->assertSame(0, $code);
        $this->assertStringContainsString('REPORT ONLY: nothing was changed', $out);
        $this->assertStringContainsString('Old Test Mentor', $out);
        $this->assertStringContainsString('sessions as provider', $out);
        $this->assertStringContainsString('to:   archived-user-'.$u->id.'-'.bin2hex(self::EMAIL).'@archive.invalid', $out);
        $this->assertStringContainsString($this->phrase($u), $out);
        $this->assertStringContainsString('--restore --restore-email='.self::EMAIL, $out);
        $this->assertSame($before, $this->snapshot($u));
        $this->assertSame(self::EMAIL, $u->fresh()->email);
    }

    public function test_the_account_must_match_exactly_and_admins_are_never_moved(): void
    {
        $u = $this->target();

        [$code, $out] = $this->run_(['--user-id' => $u->id, '--expect-email' => 'someone@else.test', '--expect-role' => 'mentor']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('different e-mail', $out);

        [$code, $out] = $this->run_(['--user-id' => $u->id, '--expect-email' => self::EMAIL, '--expect-role' => 'student']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString("has role 'mentor'", $out);

        $this->assertSame(1, $this->run_(['--user-id' => 9999, '--expect-email' => self::EMAIL, '--expect-role' => 'mentor'])[0]);
        $this->assertSame(1, $this->run_(['--user-id' => $u->id])[0]); // expectations are required

        $u->forceFill(['role' => 'admin'])->save();
        [$code, $out] = $this->run_(['--user-id' => $u->id, '--expect-email' => self::EMAIL, '--expect-role' => 'admin']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('never moved', $out);
        $this->assertSame(self::EMAIL, $u->fresh()->email);
    }

    public function test_accounts_that_show_real_use_are_refused_even_with_the_approval(): void
    {
        $u = $this->target();
        $student = User::create(['name' => 'S', 'email' => 's@example.test', 'password' => 'x-Passw0rd!', 'role' => 'student']);
        $profile = MentorProfile::where('user_id', $u->id)->first();
        $session = MentorSession::create([
            'mentor_profile_id' => $profile->id, 'mentor_id' => $u->id, 'student_id' => $student->id, 'type' => 'zoom',
            'status' => 'completed', 'scheduled_at' => '2026-10-01 10:00:00', 'price_cents' => 1000, 'payment_status' => 'unpaid', 'timezone' => 'UTC',
        ]);

        [$code, $out] = $this->run_($this->args($u, ['--apply' => true, '--confirm-disposable' => true, '--approval' => $this->phrase($u)]));
        $this->assertSame(1, $code);
        $this->assertStringContainsString('completed sessions: it shows real use', $out);
        $this->assertSame(self::EMAIL, $u->fresh()->email);

        $session->update(['status' => 'pending']);
        $plan = Plan::create(['code' => 'free', 'name' => 'Free', 'price_cents' => 0, 'interval' => 'monthly', 'features' => []]);
        DB::table('orders')->insert(['user_id' => $u->id, 'plan_id' => $plan->id, 'amount_cents' => 1000, 'currency' => 'USD', 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        [$code, $out] = $this->run_($this->args($u, ['--apply' => true, '--confirm-disposable' => true, '--approval' => $this->phrase($u)]));
        $this->assertSame(1, $code);
        $this->assertStringContainsString('orders: it shows real use', $out);
        $this->assertSame(self::EMAIL, $u->fresh()->email);
    }

    public function test_apply_needs_the_confirmation_flag_and_the_exact_phrase(): void
    {
        $u = $this->target();

        foreach ([
            ['--apply' => true],
            ['--apply' => true, '--confirm-disposable' => true],
            ['--apply' => true, '--confirm-disposable' => true, '--approval' => 'yes'],
            ['--apply' => true, '--approval' => $this->phrase($u)],
            ['--apply' => true, '--confirm-disposable' => true, '--approval' => $this->phrase($u).' '],
        ] as $options) {
            [$code, $out] = $this->run_($this->args($u, $options));
            $this->assertSame(1, $code);
            $this->assertStringContainsString('REFUSED', $out);
            $this->assertSame(self::EMAIL, $u->fresh()->email);
        }
    }

    public function test_apply_moves_only_the_email_and_keeps_everything_else(): void
    {
        $u = $this->target();
        $student = User::create(['name' => 'S', 'email' => 's@example.test', 'password' => 'x-Passw0rd!', 'role' => 'student']);
        Conversation::create(['student_id' => $student->id, 'mentor_id' => $u->id, 'mentor_profile_id' => $u->mentorProfile->id]);
        $before = $this->snapshot($u);
        $conversations = Conversation::count();

        [$code, $out] = $this->run_($this->args($u, ['--apply' => true, '--confirm-disposable' => true, '--approval' => $this->phrase($u)]));

        $this->assertSame(0, $code);
        $archived = 'archived-user-'.$u->id.'-'.bin2hex(self::EMAIL).'@archive.invalid';
        $this->assertStringContainsString('DONE', $out);
        $this->assertStringContainsString($archived, $out);
        $this->assertSame($archived, $u->fresh()->email);
        $this->assertNull(User::where('email', self::EMAIL)->first());          // the address is free
        $this->assertSame($before, $this->snapshot($u));                         // nothing else changed, nothing deleted
        $this->assertSame($conversations, Conversation::count());
        $this->assertTrue(\Hash::check('Old-Passw0rd!', $u->fresh()->password)); // password untouched
    }

    public function test_after_the_release_all_three_new_accounts_can_be_created(): void
    {
        $u = $this->target();
        $this->run_($this->args($u, ['--apply' => true, '--confirm-disposable' => true, '--approval' => $this->phrase($u)]));

        $code = Artisan::call('talimi:create-test-accounts', ['--staging-host' => self::HOST]);

        $this->assertSame(0, $code);
        $this->assertSame('admin', User::where('email', self::EMAIL)->value('role'));
        $this->assertSame('mentor', User::where('email', 'mentor@talimi.co')->value('role'));
        $this->assertSame('student', User::where('email', 'student@talimi.co')->value('role'));
        $this->assertSame('mentor', $u->fresh()->role);                          // the old account is still its own mentor
    }

    public function test_restore_is_refused_while_the_address_is_taken_and_works_once_it_is_free(): void
    {
        $u = $this->target();
        $this->run_($this->args($u, ['--apply' => true, '--confirm-disposable' => true, '--approval' => $this->phrase($u)]));
        Artisan::call('talimi:create-test-accounts', ['--staging-host' => self::HOST]);
        $new = User::where('email', self::EMAIL)->firstOrFail();
        $restore = ['--user-id' => $u->id, '--restore' => true, '--restore-email' => self::EMAIL];
        $phrase = "I APPROVE RESTORING ".self::EMAIL." TO USER {$u->id} ON ".self::HOST;

        // the new admin holds the address: refused, and nothing is touched automatically
        [$code, $out] = $this->run_($restore + ['--apply' => true, '--approval' => $phrase]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString("in use by user {$new->id}", $out);
        $this->assertSame(self::EMAIL, $new->fresh()->email);

        // the owner archives the new account's address by hand; then a report, then the restore
        $new->forceFill(['email' => 'new-admin-archived@example.test'])->save();
        [$code, $out] = $this->run_($restore);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('REPORT ONLY', $out);
        $this->assertStringContainsString('archived-user-', $u->fresh()->email);

        $this->assertSame(1, $this->run_($restore + ['--apply' => true, '--approval' => 'nope'])[0]);
        [$code, $out] = $this->run_($restore + ['--apply' => true, '--approval' => $phrase]);
        $this->assertSame(0, $code);
        $this->assertSame(self::EMAIL, $u->fresh()->email);
        $this->assertSame('Old Test Mentor', $u->fresh()->name);
    }

    public function test_restore_only_works_on_a_matching_archived_account(): void
    {
        $u = $this->target();
        $phrase = "I APPROVE RESTORING other@example.test TO USER {$u->id} ON ".self::HOST;

        // not an archived account
        [$code, $out] = $this->run_(['--user-id' => $u->id, '--restore' => true, '--restore-email' => 'other@example.test', '--apply' => true, '--approval' => $phrase]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('does not have an archive address', $out);

        // archived, but for a different original address
        $this->run_($this->args($u, ['--apply' => true, '--confirm-disposable' => true, '--approval' => $this->phrase($u)]));
        [$code, $out] = $this->run_(['--user-id' => $u->id, '--restore' => true, '--restore-email' => 'other@example.test', '--apply' => true, '--approval' => $phrase]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('different original e-mail', $out);
        $this->assertStringContainsString('archived-user-', $u->fresh()->email);
    }

    // ---- the inspection must match the REAL migrated schema (regression: session_reviews has no mentor_id) ----

    public function test_every_table_and_column_the_inspection_reads_exists_in_the_migrated_schema(): void
    {
        foreach (ReleaseAccountEmail::REQUIRED_COLUMNS as $table => $columns) {
            $this->assertTrue(Schema::hasTable($table), "table {$table} is missing");
            foreach ($columns as $column) {
                $this->assertTrue(Schema::hasColumn($table, $column), "{$table}.{$column} is missing");
            }
        }
        // the column the first version wrongly used: reviews belong to a session and a profile, not to a mentor id
        $this->assertFalse(Schema::hasColumn('session_reviews', 'mentor_id'));
        $this->assertTrue(Schema::hasColumn('session_reviews', 'mentor_profile_id'));
        $this->assertTrue(Schema::hasColumn('session_reviews', 'mentor_session_id'));
        $this->assertTrue(Schema::hasColumn('session_reviews', 'student_id'));
    }

    public function test_the_report_runs_against_the_real_schema_and_lists_every_count(): void
    {
        $u = $this->target();

        [$code, $out] = $this->run_($this->args($u));

        $this->assertSame(0, $code);
        foreach (['orders', 'paid orders', 'sessions as provider', 'sessions as student', 'completed sessions', 'reviews', 'availability rules',
            'conversations', 'chat messages sent', 'forum threads', 'forum replies', 'calendar events', 'lectures', 'courses', 'books',
            'notifications', 'student verifications', 'issue reports', 'login tokens', 'google account linked'] as $label) {
            $this->assertStringContainsString($label, $out);
        }
        $this->assertStringContainsString('not proof that the account is a disposable test account', $out);
    }

    private function otherProfile(): MentorProfile
    {
        $other = User::create(['name' => 'Other Mentor', 'email' => 'other-mentor@example.test', 'password' => 'x-Passw0rd!', 'role' => 'mentor']);

        return MentorProfile::create(['user_id' => $other->id, 'slug' => 'other-mentor', 'profession' => 'Tutor', 'verification_status' => 'approved', 'is_listed' => true, 'timezone' => 'UTC']);
    }

    private function seedSession(MentorProfile $profile, int $studentId, string $at): int
    {
        return MentorSession::create([
            'mentor_profile_id' => $profile->id, 'mentor_id' => $profile->user_id, 'student_id' => $studentId, 'type' => 'zoom',
            'status' => 'pending', 'scheduled_at' => $at, 'price_cents' => 0, 'payment_status' => 'unpaid', 'timezone' => 'UTC',
        ])->id;
    }

    private function review(int $sessionId, int $profileId, int $studentId): void
    {
        DB::table('session_reviews')->insert([
            'mentor_session_id' => $sessionId, 'mentor_profile_id' => $profileId, 'student_id' => $studentId,
            'rating' => 5, 'status' => 'published', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_reviews_are_found_through_the_student_side_the_provider_profile_and_the_sessions(): void
    {
        $student = User::create(['name' => 'S', 'email' => 's@example.test', 'password' => 'x-Passw0rd!', 'role' => 'student']);
        $apply = fn (User $u) => $this->run_($this->args($u, ['--apply' => true, '--confirm-disposable' => true, '--approval' => $this->phrase($u)]));

        // 1) review left ABOUT the account's provider profile
        $u = $this->target();
        $profile = MentorProfile::where('user_id', $u->id)->first();
        $this->review($this->seedSession($profile, $student->id, '2026-11-01 10:00:00'), $profile->id, $student->id);
        [$code, $out] = $apply($u);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('reviews: it shows real use', $out);
        $this->assertSame(self::EMAIL, $u->fresh()->email);
        DB::table('session_reviews')->delete();
        MentorSession::query()->delete();

        // 2) review the account wrote as a STUDENT of another provider
        $other = $this->otherProfile();
        $this->review($this->seedSession($other, $u->id, '2026-11-02 10:00:00'), $other->id, $u->id);
        [$code, $out] = $apply($u);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('reviews: it shows real use', $out);
        DB::table('session_reviews')->delete();
        MentorSession::query()->delete();

        // 3) only indirectly: the review points at one of the account's sessions but names someone else
        $this->review($this->seedSession($profile, $student->id, '2026-11-03 10:00:00'), $other->id, $student->id);
        [$code, $out] = $apply($u);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('reviews: it shows real use', $out);
        $this->assertSame(self::EMAIL, $u->fresh()->email);

        // and with none of them the same call is allowed
        DB::table('session_reviews')->delete();
        MentorSession::query()->delete();
        [$code] = $apply($u);
        $this->assertSame(0, $code);
    }

    public function test_a_schema_mismatch_stops_the_command_loudly_and_nothing_is_changed(): void
    {
        $u = $this->target();
        Schema::rename('support_reports', 'support_reports_missing');

        foreach ([[], ['--apply' => true, '--confirm-disposable' => true, '--approval' => $this->phrase($u)]] as $extra) {
            [$code, $out] = $this->run_($this->args($u, $extra));

            $this->assertSame(1, $code);
            $this->assertStringContainsString('the safety inspection cannot be done', $out);
            $this->assertStringContainsString('support_reports (table missing)', $out);
            $this->assertStringContainsString('Do not treat the account as disposable', $out);
            $this->assertStringNotContainsString('REPORT ONLY', $out);   // no plan is offered without a complete inspection
            $this->assertStringNotContainsString('DONE', $out);
            $this->assertSame(self::EMAIL, $u->fresh()->email);
        }
    }
}
