<?php

namespace Tests\Feature;

use App\Enums\LectureStatus;
use App\Jobs\ProcessLectureJob;
use App\Models\AppNotification;
use App\Models\Course;
use App\Models\Lecture;
use App\Models\UsageCounter;
use App\Models\User;
use App\Services\AiService;
use App\Services\NotificationService;
use App\Services\StudyActivityService;
use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Queue\Worker;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery;
use ReflectionMethod;
use Tests\TestCase;

/**
 * What happens to a lecture when ProcessLectureJob times out, throws, or fails
 * for good (AUD-P1-005). Every AI call is mocked; nothing leaves the process.
 *
 * Before $failOnTimeout, a timed-out attempt left the lecture in Transcribing and
 * the queue's next attempt skipped it ("processing already started"), so the
 * lecture sat there until the 1800s heartbeat window expired and someone retried
 * it by hand. Now the timeout fails the job, failed() marks the lecture Failed,
 * the owner is notified, and the normal retry flow picks it up.
 */
class LectureFailureRecoveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(); // lectureFailed() may email the owner.
    }

    private function makeLecture(array $attributes = []): Lecture
    {
        $user = User::create([
            'name' => 'Student',
            'email' => uniqid('s-', true).'@example.com',
            'password' => 'password',
        ]);
        $course = Course::create(['user_id' => $user->id, 'name' => 'Biology']);

        // Intake already charged this upload (LectureIntake::store is the only
        // place uploads_used is incremented).
        UsageCounter::create([
            'user_id' => $user->id,
            'period' => now()->format('Y-m'),
            'uploads_used' => 1,
        ]);

        return Lecture::create(array_merge([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'title' => 'Lecture 1',
            'lecture_no' => 1,
            'language' => 'en',
            'audio_path' => 'lectures/one.webm',
            'audio_mime' => 'audio/webm',
            'audio_size' => 1024,
            'status' => LectureStatus::Queued,
        ], $attributes));
    }

    private function uploadsUsed(Lecture $lecture): int
    {
        return (int) UsageCounter::where('user_id', $lecture->user_id)->sum('uploads_used');
    }

    /** Puts the lecture in the state a worker leaves it in mid-transcription. */
    private function markInFlight(Lecture $lecture): void
    {
        $lecture->update([
            'status' => LectureStatus::Transcribing,
            'progress_stage' => 'transcribing',
            'processing_started_at' => now(),
            'heartbeat_at' => now(),
        ]);
    }

    /** Pushes the job onto the database queue and reserves it like a worker would. */
    private function reserveOnDatabaseQueue(Lecture $lecture): QueueJob
    {
        Queue::connection('database')->push(new ProcessLectureJob($lecture));

        $job = Queue::connection('database')->pop('default');
        $this->assertNotNull($job, 'The job should have been reserved from the database queue.');

        return $job;
    }

    /** Runs the same check the worker's SIGALRM handler runs when $timeout elapses. */
    private function simulateWorkerTimeout(QueueJob $job): void
    {
        // On a timeout Job::fail() rolls the failed-jobs DB connection back to
        // level 0 so a half-finished transaction cannot leak. Here that would also
        // discard RefreshDatabase's wrapping transaction, so it is switched off.
        config()->set('queue.failed.database', null);

        $worker = app('queue.worker');
        $exception = TimeoutExceededException::forJob($job);

        $method = new ReflectionMethod(Worker::class, 'markJobAsFailedIfItShouldFailOnTimeout');
        $method->invoke($worker, $job->getConnectionName(), $job, $exception);
    }

    private function successfulAi(): AiService
    {
        $ai = Mockery::mock(AiService::class);
        $ai->shouldReceive('transcribe')->once()->andReturn('A transcript.');
        $ai->shouldReceive('summarize')->once()->andReturn([
            'content' => "# Summary\n\nText.",
            'tokens_used' => 10,
            'model' => 'fake-model',
        ]);
        $ai->shouldReceive('generateFlashcards')->once()->andReturn([
            ['front' => 'Q', 'back' => 'A'],
        ]);

        return $ai;
    }

    /* ------------------------------- (a) timeout ------------------------------- */

    public function test_the_queued_payload_asks_the_worker_to_fail_on_timeout(): void
    {
        $lecture = $this->makeLecture();

        $job = $this->reserveOnDatabaseQueue($lecture);

        $this->assertTrue($job->shouldFailOnTimeout());
        $this->assertSame(1800, $job->timeout());
        $this->assertSame(3, $job->maxTries());
    }

    public function test_a_worker_timeout_marks_the_lecture_failed_and_notifies_the_owner(): void
    {
        $lecture = $this->makeLecture();
        $job = $this->reserveOnDatabaseQueue($lecture);
        $this->markInFlight($lecture);

        $this->simulateWorkerTimeout($job);

        $fresh = $lecture->fresh();
        $this->assertSame(LectureStatus::Failed, $fresh->status, 'A timed-out lecture must not stay in Transcribing.');
        $this->assertSame(ProcessLectureJob::TIMEOUT_FAILURE_REASON, $fresh->failure_reason);
        $this->assertSame('failed', $fresh->processingState());

        $this->assertTrue($job->hasFailed());
        $this->assertSame(0, DB::table('jobs')->count(), 'The timed-out job must not be redelivered.');

        $this->assertTrue(
            AppNotification::where('user_id', $lecture->user_id)->where('type', 'lecture.failed')->exists(),
            'The owner must be told the recording failed.'
        );
    }

    public function test_a_lecture_that_timed_out_can_be_retried_and_completes(): void
    {
        $lecture = $this->makeLecture();
        $job = $this->reserveOnDatabaseQueue($lecture);
        $this->markInFlight($lecture);
        $this->simulateWorkerTimeout($job);

        // The student presses "Continue": the normal retry endpoint must accept it
        // immediately rather than waiting out the 1800s heartbeat window.
        Bus::fake();
        $this->actingAs($lecture->user)
            ->postJson("/api/v1/lectures/{$lecture->id}/retry")
            ->assertOk()
            ->assertJsonPath('status', LectureStatus::Queued->value);
        Bus::assertDispatched(ProcessLectureJob::class);

        $notifications = Mockery::mock(NotificationService::class);
        $notifications->shouldReceive('lectureReady')->once();

        (new ProcessLectureJob($lecture->fresh()))
            ->handle($this->successfulAi(), $notifications, app(StudyActivityService::class));

        $fresh = $lecture->fresh(['summary']);
        $this->assertSame(LectureStatus::Ready, $fresh->status);
        $this->assertNotNull($fresh->summary);
        $this->assertSame(1, $this->uploadsUsed($lecture), 'A timeout and a retry must not charge the upload again.');
    }

    public function test_a_stale_redelivery_of_an_in_flight_lecture_does_no_paid_work(): void
    {
        // Guard that still matters if a retry_after is ever set below $timeout:
        // a second copy of a running job must not call the AI again.
        $lecture = $this->makeLecture();
        $this->markInFlight($lecture);

        $ai = Mockery::mock(AiService::class);
        $ai->shouldNotReceive('transcribe');

        $job = (new ProcessLectureJob($lecture))->withFakeQueueInteractions();
        $job->job->attempts = 2;
        $job->handle($ai, Mockery::mock(NotificationService::class));

        $this->assertSame(LectureStatus::Transcribing, $lecture->fresh()->status);
    }

    /* ------------------------------ (b) exception ------------------------------ */

    public function test_a_transient_exception_is_retried_by_the_next_attempt(): void
    {
        $lecture = $this->makeLecture();

        $failing = Mockery::mock(AiService::class);
        $failing->shouldReceive('transcribe')->once()->andThrow(new \RuntimeException('Connection reset'));

        $first = (new ProcessLectureJob($lecture))->withFakeQueueInteractions();
        $first->job->attempts = 1;

        try {
            $first->handle($failing, Mockery::mock(NotificationService::class));
            $this->fail('A transient failure must be rethrown so the queue retries it.');
        } catch (\RuntimeException) {
            // expected
        }

        $this->assertSame(LectureStatus::Failed, $lecture->fresh()->status);

        $notifications = Mockery::mock(NotificationService::class);
        $notifications->shouldReceive('lectureReady')->once();

        $second = (new ProcessLectureJob($lecture->fresh()))->withFakeQueueInteractions();
        $second->job->attempts = 2;
        $second->handle($this->successfulAi(), $notifications, app(StudyActivityService::class));

        $this->assertSame(LectureStatus::Ready, $lecture->fresh()->status);
        $this->assertSame(1, $this->uploadsUsed($lecture), 'Queue retries must not charge the upload again.');
    }

    /* ---------------------------- (c) final failure ---------------------------- */

    public function test_final_failure_marks_the_lecture_failed_and_retryable_without_charging_again(): void
    {
        $lecture = $this->makeLecture();
        $this->markInFlight($lecture);

        $job = (new ProcessLectureJob($lecture))->withFakeQueueInteractions();
        $job->job->attempts = 3;
        $job->failed(new \RuntimeException('Gemini 500'));

        $fresh = $lecture->fresh();
        $this->assertSame(LectureStatus::Failed, $fresh->status);
        $this->assertSame('Max retries exceeded: Gemini 500', $fresh->failure_reason);
        $this->assertTrue(app(\App\Services\LectureRetry::class)->canRetry($fresh));
        $this->assertSame(1, $this->uploadsUsed($lecture));
    }
}
