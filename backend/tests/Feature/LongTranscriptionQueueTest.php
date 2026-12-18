<?php

namespace Tests\Feature;

use App\Enums\LectureStatus;
use App\Exceptions\TranscriptionBudgetReachedException;
use App\Jobs\ProcessLectureJob;
use App\Models\Course;
use App\Models\Lecture;
use App\Models\User;
use App\Services\AiService;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

/**
 * Queue behaviour of long recordings: a worker that spends its time budget hands the lecture back (never failed, never lost),
 * and the queue timing keeps a running job from being reserved a second time. Gemini is mocked; nothing leaves the process.
 */
class LongTranscriptionQueueTest extends TestCase
{
    use RefreshDatabase;

    private function lecture(): Lecture
    {
        $user = User::create(['name' => 'S', 'email' => uniqid('q-', true).'@example.com', 'password' => 'password']);
        $course = Course::create(['user_id' => $user->id, 'name' => 'Bio']);

        return Lecture::create([
            'user_id' => $user->id, 'course_id' => $course->id, 'title' => 'Long', 'lecture_no' => 1, 'language' => 'en',
            'audio_path' => 'lectures/long.webm', 'audio_mime' => 'audio/webm', 'audio_size' => 1024, 'status' => LectureStatus::Queued,
            'duration_seconds' => 7200,
        ]);
    }

    public function test_a_spent_time_budget_requeues_the_lecture_instead_of_failing_it(): void
    {
        Http::fake();
        Queue::fake();
        $lecture = $this->lecture();

        $ai = Mockery::mock(AiService::class);
        $ai->shouldReceive('transcribe')->once()->andThrow(new TranscriptionBudgetReachedException('budget'));
        $ai->shouldNotReceive('summarize');
        $ai->shouldNotReceive('generateFlashcards');

        (new ProcessLectureJob($lecture))->handle($ai, app(NotificationService::class));

        $fresh = $lecture->fresh();
        $this->assertSame(LectureStatus::Queued, $fresh->status);          // not Failed, not stuck in Transcribing
        $this->assertNull($fresh->failure_reason);
        Queue::assertPushed(ProcessLectureJob::class, 1);                   // exactly one continuation job
    }

    public function test_the_job_timeout_is_below_the_reservation_window_and_the_budget_below_the_timeout(): void
    {
        $timeout = (new ProcessLectureJob($this->lecture()))->timeout;
        $retryAfter = (int) config('queue.connections.database.retry_after');

        $this->assertTrue((new ProcessLectureJob($this->lecture()))->failOnTimeout);
        $this->assertGreaterThan($timeout, $retryAfter);                    // a running job is never reserved a second time
        $this->assertLessThan($timeout, (int) config('media.transcription.job_budget_seconds')); // the budget ends the run before the kill
        // one chunk (provider timeout + FFmpeg) must fit between the end of the budget and the kill
        $this->assertGreaterThan(300, $timeout - (int) config('media.transcription.job_budget_seconds'));
    }
}
