<?php

namespace Tests\Feature;

use App\Enums\LectureStatus;
use App\Exceptions\AiRateLimitedException;
use App\Exceptions\AiRequestFailedException;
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

class LectureFailureRetryTest extends TestCase
{
    use RefreshDatabase;

    private function makeLecture(): Lecture
    {
        $user = User::create([
            'name' => 'Student',
            'email' => uniqid('s-', true).'@example.com',
            'password' => 'password',
        ]);
        $course = Course::create(['user_id' => $user->id, 'name' => 'Biology']);

        return Lecture::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'title' => 'Lecture 1',
            'lecture_no' => 1,
            'language' => 'en',
            'audio_path' => 'lectures/one.webm',
            'audio_mime' => 'audio/webm',
            'audio_size' => 1024,
            'status' => LectureStatus::Queued,
        ]);
    }

    public function test_a_deterministic_failure_is_not_retried(): void
    {
        $lecture = $this->makeLecture();

        $ai = Mockery::mock(AiService::class);
        $ai->shouldReceive('transcribe')->once()
            ->andThrow(new AiRequestFailedException('Gemini transcription was blocked (OTHER)'));

        // A blocked prompt fails identically every time, so the job must give up at once
        // rather than re-sending the whole recording twice more.
        $job = Mockery::mock(ProcessLectureJob::class, [$lecture])->makePartial();
        $job->shouldReceive('fail')->once();

        $job->handle($ai, Mockery::mock(NotificationService::class));

        $this->assertSame(LectureStatus::Failed, $lecture->fresh()->status);
        $this->assertStringContainsString('blocked', $lecture->fresh()->failure_reason);
        $this->assertStringNotContainsString('Max retries', $lecture->fresh()->failure_reason);
    }

    public function test_a_rate_limit_is_still_retried(): void
    {
        $lecture = $this->makeLecture();

        $ai = Mockery::mock(AiService::class);
        $ai->shouldReceive('transcribe')->once()
            ->andThrow(new AiRateLimitedException('Gemini quota exhausted'));

        $job = Mockery::mock(ProcessLectureJob::class, [$lecture])->makePartial();
        $job->shouldNotReceive('fail');

        try {
            $job->handle($ai, Mockery::mock(NotificationService::class));
            $this->fail('Expected the retryable failure to be rethrown.');
        } catch (AiRateLimitedException $e) {
            $this->assertSame('Gemini quota exhausted', $e->getMessage());
        }

        // Rethrown, so the queue schedules another attempt, but the UI must not
        // see a terminal failure while that retry is pending.
        $fresh = $lecture->fresh();
        $this->assertSame(LectureStatus::Queued, $fresh->status);
        $this->assertSame(Lecture::RETRYING_AFTER_PROVIDER_OUTAGE, $fresh->failure_reason);
        $this->assertSame('queued', $fresh->progress_stage);
    }

    public function test_final_provider_outage_attempt_is_rescheduled_instead_of_failed(): void
    {
        Bus::fake();

        $lecture = $this->makeLecture();

        $ai = Mockery::mock(AiService::class);
        $ai->shouldReceive('transcribe')->once()
            ->andThrow(new AiRateLimitedException('Gemini transcription failed: 503'));

        $job = (new ProcessLectureJob($lecture))->withFakeQueueInteractions();
        $job->job->attempts = 3;

        $job->handle($ai, Mockery::mock(NotificationService::class));
        $job->assertNotFailed();

        $fresh = $lecture->fresh();
        $this->assertSame(LectureStatus::Queued, $fresh->status);
        $this->assertSame(Lecture::RETRYING_AFTER_PROVIDER_OUTAGE, $fresh->failure_reason);
        $this->assertSame('queued', $fresh->progress_stage);

        Bus::assertDispatched(ProcessLectureJob::class, function (ProcessLectureJob $job) use ($lecture) {
            return $job->lecture->id === $lecture->id
                && $job->delay === ProcessLectureJob::PROVIDER_OUTAGE_RETRY_DELAY_SECONDS;
        });
    }

    public function test_failed_callback_reschedules_provider_outage_instead_of_marking_failed(): void
    {
        Bus::fake();

        $lecture = $this->makeLecture();

        $job = new ProcessLectureJob($lecture);
        $job->failed(new AiRateLimitedException('Gemini transcription failed: 503'));

        $fresh = $lecture->fresh();
        $this->assertSame(LectureStatus::Queued, $fresh->status);
        $this->assertSame(Lecture::RETRYING_AFTER_PROVIDER_OUTAGE, $fresh->failure_reason);
        $this->assertStringNotContainsString('Max retries', $fresh->failure_reason);

        Bus::assertDispatched(ProcessLectureJob::class, function (ProcessLectureJob $job) use ($lecture) {
            return $job->lecture->id === $lecture->id
                && $job->delay === ProcessLectureJob::PROVIDER_OUTAGE_RETRY_DELAY_SECONDS;
        });
    }
}
