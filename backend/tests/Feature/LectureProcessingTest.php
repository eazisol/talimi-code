<?php

namespace Tests\Feature;

use App\Enums\LectureStatus;
use App\Jobs\ProcessLectureJob;
use App\Models\Course;
use App\Models\Lecture;
use App\Models\User;
use App\Services\AiService;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Mockery;
use Tests\TestCase;

class LectureProcessingTest extends TestCase
{
    use RefreshDatabase;

    public function test_status_poll_rescues_a_stalled_queued_lecture(): void
    {
        Bus::fake();
        config()->set('services.lectures.rescue_queued_after', 45);
        // Sync-queue tests cannot observe starvation; allow queue re-dispatch without it.
        config()->set('services.lectures.rescue_via_queue_only', false);

        $user = $this->makeUser();
        $lecture = $this->makeLecture($user, [
            'status' => LectureStatus::Queued,
        ]);
        $lecture->forceFill(['updated_at' => now()->subSeconds(60)])->save();

        $this->actingAs($user)
            ->getJson("/api/v1/lectures/{$lecture->id}")
            ->assertOk()
            ->assertJsonPath('status', LectureStatus::Queued->value);

        // Rescue is a normal queue dispatch (not after-response) so IIS/PHP-FPM stay safe.
        Bus::assertDispatched(ProcessLectureJob::class, function (ProcessLectureJob $job) use ($lecture) {
            return $job->lecture->id === $lecture->id;
        });
    }

    public function test_status_poll_does_not_rescue_a_fresh_queued_lecture(): void
    {
        Bus::fake();
        config()->set('services.lectures.rescue_queued_after', 45);

        $user = $this->makeUser();
        $lecture = $this->makeLecture($user, [
            'status' => LectureStatus::Queued,
        ]);

        $this->actingAs($user)
            ->getJson("/api/v1/lectures/{$lecture->id}")
            ->assertOk()
            ->assertJsonPath('status', LectureStatus::Queued->value);

        Bus::assertNotDispatched(ProcessLectureJob::class);
    }

    public function test_status_poll_does_not_rescue_a_queued_provider_retry(): void
    {
        Bus::fake();
        config()->set('services.lectures.rescue_queued_after', 45);

        $user = $this->makeUser();
        $lecture = $this->makeLecture($user, [
            'status' => LectureStatus::Queued,
            'failure_reason' => Lecture::RETRYING_AFTER_PROVIDER_OUTAGE,
            'progress_stage' => 'queued',
        ]);
        $lecture->forceFill(['updated_at' => now()->subMinutes(5)])->save();

        $this->actingAs($user)
            ->getJson("/api/v1/lectures/{$lecture->id}")
            ->assertOk()
            ->assertJsonPath('status', LectureStatus::Queued->value)
            ->assertJsonPath('lecture.progress_hint', Lecture::RETRYING_AFTER_PROVIDER_OUTAGE)
            ->assertJsonPath('lecture.can_retry', false)
            ->assertJsonPath('lecture.retry_blocked_reason', 'Talimi will retry automatically shortly.');

        Bus::assertNotDispatched(ProcessLectureJob::class);
    }

    public function test_status_poll_rescues_a_stale_queued_provider_retry(): void
    {
        Bus::fake();
        config()->set('services.lectures.rescue_queued_after', 45);
        config()->set('services.lectures.rescue_via_queue_only', false);

        $user = $this->makeUser();
        $lecture = $this->makeLecture($user, [
            'status' => LectureStatus::Queued,
            'failure_reason' => Lecture::RETRYING_AFTER_PROVIDER_OUTAGE,
            'progress_stage' => 'queued',
        ]);
        $lecture->forceFill(['updated_at' => now()->subMinutes(7)])->save();

        $this->actingAs($user)
            ->getJson("/api/v1/lectures/{$lecture->id}")
            ->assertOk()
            ->assertJsonPath('lecture.status', LectureStatus::Queued->value)
            ->assertJsonPath('lecture.failure_reason', Lecture::RETRYING_AFTER_PROVIDER_OUTAGE);

        Bus::assertDispatched(ProcessLectureJob::class, function (ProcessLectureJob $job) use ($lecture) {
            return $job->lecture->id === $lecture->id;
        });
    }

    public function test_failed_lecture_status_includes_failure_reason(): void
    {
        Bus::fake();

        $user = $this->makeUser();
        $lecture = $this->makeLecture($user, [
            'status' => LectureStatus::Failed,
            'failure_reason' => 'Gemini audio upload failed: unsupported MIME type',
        ]);

        $this->actingAs($user)
            ->getJson("/api/v1/lectures/{$lecture->id}")
            ->assertOk()
            ->assertJsonPath('lecture.status', LectureStatus::Failed->value)
            ->assertJsonPath('lecture.failure_reason', 'Gemini audio upload failed: unsupported MIME type');

        Bus::assertNotDispatched(ProcessLectureJob::class);
    }

    public function test_status_poll_reschedules_a_failed_provider_outage(): void
    {
        Bus::fake();

        $user = $this->makeUser();
        $lecture = $this->makeLecture($user, [
            'status' => LectureStatus::Failed,
            'failure_reason' => 'Max retries exceeded: Gemini transcription failed: { "error": { "code": 503, "status": "UNAVAILABLE" } }',
        ]);

        $this->actingAs($user)
            ->getJson("/api/v1/lectures/{$lecture->id}")
            ->assertOk()
            ->assertJsonPath('lecture.status', LectureStatus::Queued->value)
            ->assertJsonPath('lecture.failure_reason', Lecture::RETRYING_AFTER_PROVIDER_OUTAGE)
            ->assertJsonPath('lecture.progress_hint', Lecture::RETRYING_AFTER_PROVIDER_OUTAGE)
            ->assertJsonPath('lecture.can_retry', false)
            ->assertJsonPath('lecture.retry_blocked_reason', 'Talimi will retry automatically shortly.');

        $fresh = $lecture->fresh();
        $this->assertSame(LectureStatus::Queued, $fresh->status);
        $this->assertSame(Lecture::RETRYING_AFTER_PROVIDER_OUTAGE, $fresh->failure_reason);

        Bus::assertDispatched(ProcessLectureJob::class, function (ProcessLectureJob $job) use ($lecture) {
            return $job->lecture->id === $lecture->id
                && $job->delay === ProcessLectureJob::PROVIDER_OUTAGE_RETRY_DELAY_SECONDS;
        });
    }

    public function test_status_poll_reschedules_old_failed_empty_transcription(): void
    {
        Bus::fake();

        $user = $this->makeUser();
        $lecture = $this->makeLecture($user, [
            'status' => LectureStatus::Failed,
            'failure_reason' => 'Max retries exceeded: Gemini transcription returned empty text',
        ]);

        $this->actingAs($user)
            ->getJson("/api/v1/lectures/{$lecture->id}")
            ->assertOk()
            ->assertJsonPath('lecture.status', LectureStatus::Queued->value)
            ->assertJsonPath('lecture.failure_reason', Lecture::RETRYING_AFTER_PROVIDER_OUTAGE)
            ->assertJsonPath('lecture.progress_hint', Lecture::RETRYING_AFTER_PROVIDER_OUTAGE);

        Bus::assertDispatched(ProcessLectureJob::class, function (ProcessLectureJob $job) use ($lecture) {
            return $job->lecture->id === $lecture->id
                && $job->delay === ProcessLectureJob::PROVIDER_OUTAGE_RETRY_DELAY_SECONDS;
        });
    }

    public function test_process_lecture_job_skips_an_already_claimed_lecture(): void
    {
        $lecture = $this->makeLecture($this->makeUser(), [
            'status' => LectureStatus::Transcribing,
        ]);

        $ai = Mockery::mock(AiService::class);
        $ai->shouldNotReceive('transcribe');

        (new ProcessLectureJob($lecture))->handle($ai, Mockery::mock(NotificationService::class));

        $this->assertSame(LectureStatus::Transcribing, $lecture->fresh()->status);
    }

    public function test_repeated_status_polls_dispatch_only_one_rescue_job(): void
    {
        Bus::fake();
        config()->set('services.lectures.rescue_queued_after', 45);
        config()->set('services.lectures.rescue_via_queue_only', false);

        $user = $this->makeUser();
        $lecture = $this->makeLecture($user, ['status' => LectureStatus::Queued]);
        $lecture->forceFill(['updated_at' => now()->subSeconds(120)])->save();

        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($user)->getJson("/api/v1/lectures/{$lecture->id}")->assertOk();
        }

        Bus::assertDispatchedTimes(ProcessLectureJob::class, 1);
    }

    public function test_two_retries_of_a_failed_lecture_dispatch_one_job(): void
    {
        Bus::fake();

        $user = $this->makeUser();
        $lecture = $this->makeLecture($user, [
            'status' => LectureStatus::Failed,
            'failure_reason' => 'Processing failed.',
        ]);

        $this->actingAs($user)->postJson("/api/v1/lectures/{$lecture->id}/retry")->assertOk();
        // Second click while the first job is still waiting: refused, not duplicated.
        $this->actingAs($user)->postJson("/api/v1/lectures/{$lecture->id}/retry")->assertStatus(422);

        Bus::assertDispatchedTimes(ProcessLectureJob::class, 1);
    }

    public function test_stalled_recovery_runs_twice_without_duplicate_dispatch(): void
    {
        Bus::fake();

        $lecture = $this->makeLecture($this->makeUser(), [
            'status' => LectureStatus::Transcribing,
            'heartbeat_at' => now()->subHours(2),
        ]);

        $this->artisan('lectures:recover-stalled')->assertExitCode(0);
        $this->artisan('lectures:recover-stalled')->assertExitCode(0);

        Bus::assertDispatchedTimes(ProcessLectureJob::class, 1);
        $this->assertSame(LectureStatus::Queued, $lecture->fresh()->status);
    }

    public function test_stalled_recovery_and_queued_rescue_skip_archived_lectures(): void
    {
        Bus::fake();
        config()->set('services.lectures.rescue_via_queue_only', false);

        $user = $this->makeUser();
        $stalled = $this->makeLecture($user, [
            'status' => LectureStatus::Transcribing,
            'heartbeat_at' => now()->subHours(2),
        ]);
        $stalled->delete();

        $this->artisan('lectures:recover-stalled')->assertExitCode(0);
        Bus::assertNotDispatched(ProcessLectureJob::class);
        $this->assertSame(LectureStatus::Transcribing, Lecture::withTrashed()->find($stalled->id)->status);
    }

    public function test_the_job_skips_an_archived_queued_lecture_without_calling_the_ai(): void
    {
        $lecture = $this->makeLecture($this->makeUser(), ['status' => LectureStatus::Queued]);
        $lecture->delete();

        $ai = Mockery::mock(AiService::class);
        $ai->shouldNotReceive('transcribe');

        (new ProcessLectureJob($lecture))->handle($ai, Mockery::mock(NotificationService::class));

        $this->assertSame(LectureStatus::Queued, Lecture::withTrashed()->find($lecture->id)->status);
        $this->assertNull(Lecture::withTrashed()->find($lecture->id)->summary);
    }

    private function makeUser(): User
    {
        return User::create([
            'name' => 'Test User',
            'email' => uniqid('student-', true).'@example.com',
            'password' => 'password',
        ]);
    }

    private function makeLecture(User $user, array $attributes = []): Lecture
    {
        $course = Course::create(['user_id' => $user->id, 'name' => 'Biology']);

        return Lecture::create(array_merge([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'title' => 'Lecture 1',
            'lecture_no' => 1,
            'language' => 'en',
            'audio_path' => 'audio/one.mp3',
            'audio_mime' => 'audio/mpeg',
            'audio_size' => 1024,
            'status' => LectureStatus::Queued,
        ], $attributes));
    }
}
