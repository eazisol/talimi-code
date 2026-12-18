<?php

namespace Tests\Feature;

use App\Enums\LectureStatus;
use App\Models\Course;
use App\Models\Lecture;
use App\Models\LectureQuotaSlot;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\AudioDurationProbe;
use App\Services\UploadQuota;
use Carbon\CarbonImmutable;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Free plan policy (#15, client decision 2026-11-27): 3 lectures per week, 120 minutes per lecture, renewing weekly.
 * The week is Sunday 00:00 to Saturday 23:59:59 in Asia/Jerusalem (a documented proposal). Other plans are unchanged.
 */
class FreePlanWeeklyQuotaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('private');
        $this->seed(PlanSeeder::class);
        $this->probe(30 * 60);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        \Illuminate\Support\Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(string $email = 'free@example.com'): User
    {
        return User::create(['name' => 'S', 'email' => $email, 'password' => 'password']);
    }

    private function probe(?int $seconds): void
    {
        $this->mock(AudioDurationProbe::class, fn ($m) => $m->shouldReceive('seconds')->andReturn($seconds));
    }

    private function wav(int $variant = 0): string
    {
        $data = str_repeat("\x00\x01", 800).pack('v', $variant); // a different file per variant (the server hashes the bytes)

        return 'RIFF'.pack('V', 36 + strlen($data)).'WAVEfmt '.pack('V', 16).pack('v', 1).pack('v', 1)
            .pack('V', 8000).pack('V', 16000).pack('v', 2).pack('v', 16).'data'.pack('V', strlen($data)).$data;
    }

    private function upload(User $user, int $variant)
    {
        $course = Course::firstOrCreate(['user_id' => $user->id, 'name' => 'C']);

        return $this->actingAs($user)->post('/api/v1/lectures', [
            'audio' => UploadedFile::fake()->createWithContent('l'.$variant.'.wav', $this->wav($variant)),
            'course_id' => $course->id, 'lecture_no' => $variant + 1,
        ], ['Accept' => 'application/json']);
    }

    private function now(string $iso): void
    {
        $t = CarbonImmutable::parse($iso, 'Asia/Jerusalem');
        CarbonImmutable::setTestNow($t);
        \Illuminate\Support\Carbon::setTestNow($t);
    }

    public function test_three_lectures_a_week_then_a_clear_message_with_the_renewal_date(): void
    {
        $this->now('2026-12-02 12:00:00'); // a Wednesday
        $user = $this->user();

        for ($i = 0; $i < 3; $i++) {
            $this->upload($user, $i)->assertCreated();
        }
        $this->assertSame(3, LectureQuotaSlot::where('user_id', $user->id)->count());

        $response = $this->upload($user, 3)->assertStatus(403)->assertJsonPath('code', 'QUOTA_EXCEEDED');
        $this->assertStringContainsString('3 lectures for this week', $response->json('message'));
        $this->assertStringContainsString('2026-12-06', $response->json('message'), 'renews on the next Sunday');
        $this->assertSame(0, $response->json('usage.remaining'));
        $this->assertSame('weekly', $response->json('usage.mode'));
        $this->assertSame(3, Lecture::where('user_id', $user->id)->count(), 'the refused upload leaves no lecture behind');
    }

    public function test_the_allowance_renews_on_sunday_midnight_jerusalem_time(): void
    {
        $this->now('2026-12-05 23:59:30'); // Saturday, last minute of the week
        $user = $this->user();
        for ($i = 0; $i < 3; $i++) {
            $this->upload($user, $i)->assertCreated();
        }
        $this->upload($user, 3)->assertStatus(403);

        $usage = app(UploadQuota::class)->summary($user);
        $this->assertSame('2026-12-06T00:00:00+02:00', $usage['renews_at']);
        $this->assertSame(0, $usage['remaining']);

        $this->now('2026-12-06 00:00:01'); // Sunday: a new week
        $this->assertSame(3, app(UploadQuota::class)->summary($user)['remaining']);
        $this->upload($user, 4)->assertCreated();
        $this->assertSame(1, app(UploadQuota::class)->summary($user)['uploads_used']);
    }

    public function test_a_lecture_longer_than_120_minutes_is_refused_and_there_is_no_shared_balance(): void
    {
        $this->now('2026-12-02 12:00:00');
        $user = $this->user();

        $this->probe(121 * 60);
        $this->upload($user, 0)->assertStatus(422)->assertJsonPath('code', 'LECTURE_TOO_LONG')->assertJsonPath('max_minutes', 120);

        // 3 x 120 minutes (360 minutes in total) is allowed: the cap is per lecture, not a shared balance.
        $this->probe(120 * 60);
        for ($i = 1; $i <= 3; $i++) {
            $this->upload($user, $i)->assertCreated();
        }
        $this->assertSame(0, LectureQuotaSlot::where('user_id', $user->id)->count() - 3);
        // a refused (too long) upload consumed nothing
        $this->assertSame(3, Lecture::where('user_id', $user->id)->count());
    }

    public function test_retrying_a_lecture_never_consumes_another_allowance(): void
    {
        $this->now('2026-12-02 12:00:00');
        $user = $this->user();
        $first = $this->upload($user, 0)->assertCreated()->json('lecture.id');
        $this->upload($user, 1)->assertCreated();
        $this->upload($user, 2)->assertCreated();
        Lecture::whereKey($first)->update(['status' => LectureStatus::Failed, 'failure_reason' => 'x']);

        $this->actingAs($user)->postJson("/api/v1/lectures/{$first}/retry")->assertOk();
        // it fails again and is retried again: still the same single allowance
        Lecture::whereKey($first)->update(['status' => LectureStatus::Failed, 'failure_reason' => 'x']);
        $this->actingAs($user)->postJson("/api/v1/lectures/{$first}/retry")->assertOk();

        $this->assertSame(3, LectureQuotaSlot::where('user_id', $user->id)->count());
        $this->assertSame(1, LectureQuotaSlot::where('lecture_id', $first)->count());
        $this->upload($user, 3)->assertStatus(403);
    }

    public function test_deleting_or_archiving_a_lecture_does_not_hand_the_allowance_back(): void
    {
        $this->now('2026-12-02 12:00:00');
        $user = $this->user();
        for ($i = 0; $i < 3; $i++) {
            $this->upload($user, $i)->assertCreated();
        }
        Lecture::where('user_id', $user->id)->get()->each->delete();

        $this->assertSame(0, app(UploadQuota::class)->summary($user)['remaining']);
        $this->upload($user, 5)->assertStatus(403);
    }

    public function test_two_simultaneous_uploads_cannot_both_take_the_last_slot(): void
    {
        $this->now('2026-12-02 12:00:00');
        $user = $this->user();
        $this->upload($user, 0)->assertCreated();
        $this->upload($user, 1)->assertCreated();
        $week = app(UploadQuota::class)->weekStart()->toDateString();

        // Simulate the other request winning the race: right after OUR count says "2 used", a competing upload commits slot 3.
        $raced = false;
        DB::listen(function ($query) use (&$raced, $user, $week) {
            if (! $raced && str_contains($query->sql, 'count(*)') && str_contains($query->sql, 'lecture_quota_slots')) {
                $raced = true;
                DB::table('lecture_quota_slots')->insert([
                    'user_id' => $user->id, 'week_start' => $week, 'slot' => 3, 'lecture_id' => null,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });

        $this->upload($user, 2)->assertStatus(403)->assertJsonPath('code', 'QUOTA_EXCEEDED');

        $this->assertTrue($raced);
        $this->assertSame(3, LectureQuotaSlot::where('user_id', $user->id)->count(), 'never more than 3 slots in a week');
        $this->assertSame(2, Lecture::where('user_id', $user->id)->count(), 'the loser left no lecture (rolled back)');
        $this->assertSame([], Storage::disk('private')->allFiles('') === [] ? [] : array_values(array_filter(
            Storage::disk('private')->allFiles(''),
            fn ($f) => ! str_contains($f, 'lectures/') || Lecture::where('audio_path', $f)->exists() === false,
        )), 'the loser\'s stored file is removed too');
    }

    public function test_the_same_file_submitted_twice_is_one_lecture_and_one_allowance(): void
    {
        $this->now('2026-12-02 12:00:00');
        $user = $this->user();

        $a = $this->upload($user, 7)->assertCreated()->json('lecture.id');
        $b = $this->upload($user, 7)->assertCreated()->json('lecture.id');

        $this->assertSame($a, $b);
        $this->assertSame(1, Lecture::where('user_id', $user->id)->count());
        $this->assertSame(1, LectureQuotaSlot::where('user_id', $user->id)->count());
        Queue::assertPushed(\App\Jobs\ProcessLectureJob::class, 1);
    }

    public function test_usage_reports_remaining_lectures_and_the_renewal_date_to_the_client(): void
    {
        $this->now('2026-12-02 12:00:00');
        $user = $this->user();
        $this->upload($user, 0)->assertCreated();

        $me = $this->actingAs($user)->getJson('/api/v1/auth/me')->assertOk();
        $this->assertSame('weekly', $me->json('usage.mode'));
        $this->assertSame(1, $me->json('usage.uploads_used'));
        $this->assertSame(3, $me->json('usage.uploads_limit'));
        $this->assertSame(2, $me->json('usage.remaining'));
        $this->assertSame('2026-12-06T00:00:00+02:00', $me->json('usage.renews_at'));
        $this->assertSame(120, $me->json('usage.max_lecture_minutes'));

        $dash = $this->actingAs($user)->getJson('/api/v1/dashboard')->assertOk();
        $this->assertSame(2, $dash->json('data.usage.remaining') ?? $dash->json('usage.remaining'));
    }

    public function test_other_plans_keep_their_monthly_allowance(): void
    {
        $this->now('2026-12-02 12:00:00');
        $user = $this->user('paid@example.com');
        Subscription::create([
            'user_id' => $user->id, 'plan_id' => Plan::where('code', 'student')->firstOrFail()->id,
            'status' => 'active', 'started_at' => now()->subDay(), 'ends_at' => now()->addMonth(),
        ]);
        $this->probe(300 * 60); // student plan has no per-lecture cap

        for ($i = 0; $i < 4; $i++) {
            $this->upload($user, $i)->assertCreated();
        }

        $usage = app(UploadQuota::class)->summary($user);
        $this->assertSame('monthly', $usage['mode']);
        $this->assertSame(4, $usage['uploads_used']);
        $this->assertSame(30, $usage['uploads_limit']);
        $this->assertSame(0, LectureQuotaSlot::where('user_id', $user->id)->count(), 'no weekly slots for paid plans');
    }

    public function test_the_week_boundary_can_be_configured(): void
    {
        config(['services.lectures.week_starts_on' => 'monday']);
        $this->now('2026-12-02 12:00:00'); // Wednesday
        $this->assertSame('2026-11-30', app(UploadQuota::class)->weekStart()->toDateString());
        $this->assertSame('2026-12-07', app(UploadQuota::class)->weekRenewsAt()->toDateString());
    }
}
