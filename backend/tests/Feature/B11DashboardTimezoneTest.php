<?php

namespace Tests\Feature;

use App\Models\StudyActivity;
use App\Models\User;
use App\Services\StudyActivityService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class B11DashboardTimezoneTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_study_day_and_streak_follow_the_student_calendar_timezone_not_utc(): void
    {
        // 22:30 UTC on Sat 5 Sep is 01:30 on Sun 6 Sep in Asia/Jerusalem (UTC+3).
        Carbon::setTestNow('2026-09-05 22:30:00');
        CarbonImmutable::setTestNow('2026-09-05 22:30:00');
        config(['app.calendar_timezone' => 'Asia/Jerusalem']);

        $user = User::create(['name' => 'Reem Ahmad', 'email' => 'tz@example.com', 'password' => 'password']);
        $service = app(StudyActivityService::class);
        $service->record($user, 600);

        $this->assertSame('2026-09-06', (string) StudyActivity::where('user_id', $user->id)->first()->activity_date);

        $res = $this->actingAs($user)->getJson('/api/v1/dashboard')->assertOk();
        $res->assertJsonPath('streak', 1);
        $res->assertJsonPath('study_minutes', 10);
        // The Monday-based strip now belongs to the week of 31 Aug..6 Sep, so 6 Sep is its last day.
        $days = $res->json('week_days');
        $this->assertSame('2026-09-06', $days[6]['date']);
        $this->assertTrue($days[6]['done']);
    }
}
