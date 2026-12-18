<?php

namespace Tests\Feature;

use App\Enums\LectureStatus;
use App\Exceptions\AiNotConfiguredException;
use App\Exceptions\AiRequestFailedException;
use App\Jobs\ProcessLectureJob;
use App\Models\AppNotification;
use App\Models\Course;
use App\Models\Lecture;
use App\Models\User;
use App\Services\AiService;
use App\Services\NotificationService;
use App\Support\SafeFailureReason;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Log;
use Mockery;
use Tests\TestCase;

/** Raw exception text (SQL, paths, provider bodies) must never reach a student. */
class B7LectureFailureSafetyTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET_SQL = 'SQLSTATE[HY000]: General error: 1 no such table: secrets (Connection: sqlite, SQL: select * from secrets) in C:\\app\\vendor\\x.php';

    private function makeLecture(): Lecture
    {
        $user = User::create(['name' => 'Student', 'email' => uniqid('s-', true).'@example.com', 'password' => 'password']);
        $course = Course::create(['user_id' => $user->id, 'name' => 'Biology']);

        return Lecture::create([
            'user_id' => $user->id, 'course_id' => $course->id, 'title' => 'Lecture 1', 'lecture_no' => 1,
            'language' => 'en', 'audio_path' => 'lectures/one.webm', 'audio_mime' => 'audio/webm',
            'audio_size' => 1024, 'status' => LectureStatus::Queued,
        ]);
    }

    private function runFailing(Lecture $lecture, \Throwable $e): void
    {
        $ai = Mockery::mock(AiService::class);
        $ai->shouldReceive('transcribe')->once()->andThrow($e);

        $job = Mockery::mock(ProcessLectureJob::class, [$lecture])->makePartial();
        $job->shouldReceive('fail')->zeroOrMoreTimes();

        try {
            $job->handle($ai, Mockery::mock(NotificationService::class));
        } catch (\Throwable) {
            // unknown throwables are rethrown for the queue to retry
        }
    }

    public function test_an_unknown_exception_stores_a_generic_reason_and_logs_the_raw_one(): void
    {
        Log::spy();
        $lecture = $this->makeLecture();

        $this->runFailing($lecture, new \RuntimeException(self::SECRET_SQL));

        $fresh = $lecture->fresh();
        $this->assertSame(LectureStatus::Failed, $fresh->status);
        $this->assertSame(SafeFailureReason::GENERIC, $fresh->failure_reason);
        $this->assertStringNotContainsString('SQLSTATE', (string) $fresh->failure_reason);

        Log::shouldHaveReceived('error')->withArgs(
            fn ($message, $context = []) => $message === 'Lecture processing failed'
                && str_contains($context['error'] ?? '', 'SQLSTATE')
        )->once();
    }

    public function test_a_provider_body_inside_an_ai_exception_is_not_exposed(): void
    {
        $lecture = $this->makeLecture();

        $this->runFailing($lecture, new AiRequestFailedException('Gemini failed: {"error":{"code":400,"message":"API key AIzaSyA1234567890abcdefghijklmnop invalid"}}'));

        $this->assertSame(SafeFailureReason::GENERIC, $lecture->fresh()->failure_reason);
    }

    public function test_known_friendly_messages_are_kept(): void
    {
        $lecture = $this->makeLecture();
        $this->runFailing($lecture, new AiRequestFailedException('Gemini transcription was blocked (OTHER)'));
        $this->assertSame('Gemini transcription was blocked (OTHER)', $lecture->fresh()->failure_reason);

        $second = $this->makeLecture();
        $this->runFailing($second, AiNotConfiguredException::make());
        $this->assertSame(AiNotConfiguredException::USER_MESSAGE, $second->fresh()->failure_reason);
    }

    public function test_the_empty_transcript_message_is_kept(): void
    {
        $lecture = $this->makeLecture();
        $ai = Mockery::mock(AiService::class);
        $ai->shouldReceive('transcribe')->once()->andReturn('');

        try {
            (new ProcessLectureJob($lecture))->withFakeQueueInteractions()->handle($ai, Mockery::mock(NotificationService::class));
        } catch (\Throwable) {
        }

        $this->assertSame('Empty transcript received', $lecture->fresh()->failure_reason);
    }

    public function test_the_final_failed_callback_is_sanitised_and_notifies_safely(): void
    {
        $lecture = $this->makeLecture();
        $job = (new ProcessLectureJob($lecture))->withFakeQueueInteractions();
        $job->job->attempts = 3;

        $job->failed(new \RuntimeException(self::SECRET_SQL));

        $fresh = $lecture->fresh();
        $this->assertSame(SafeFailureReason::GENERIC, $fresh->failure_reason);

        $notification = AppNotification::where('type', 'lecture.failed')->firstOrFail();
        $this->assertSame(SafeFailureReason::GENERIC, $notification->body);
        $this->assertStringNotContainsString('SQLSTATE', json_encode($notification->toArray()));
    }

    public function test_max_retries_prefix_and_timeout_text_still_work(): void
    {
        $lecture = $this->makeLecture();
        $job = (new ProcessLectureJob($lecture))->withFakeQueueInteractions();
        $job->job->attempts = 3;
        $job->failed(new \RuntimeException('Gemini 500'));
        $this->assertSame('Max retries exceeded: Gemini 500', $lecture->fresh()->failure_reason);

        $second = $this->makeLecture();
        $job = (new ProcessLectureJob($second))->withFakeQueueInteractions();
        $job->failed(new TimeoutExceededException('App\\Jobs\\ProcessLectureJob has timed out.'));
        $this->assertSame(ProcessLectureJob::TIMEOUT_FAILURE_REASON, $second->fresh()->failure_reason);
    }

    public function test_legacy_raw_rows_are_scrubbed_in_the_api_and_progress_hint(): void
    {
        $lecture = $this->makeLecture();
        $lecture->update(['status' => LectureStatus::Failed, 'failure_reason' => self::SECRET_SQL]);

        $this->actingAs($lecture->user)->getJson("/api/v1/lectures/{$lecture->id}")
            ->assertOk()
            ->assertJsonPath('lecture.failure_reason', SafeFailureReason::GENERIC)
            ->assertJsonPath('lecture.progress_hint', 'Failed: '.SafeFailureReason::GENERIC);

        $this->assertStringNotContainsString('SQLSTATE', $lecture->fresh()->getProgressHint());
    }

    public function test_plain_stored_reasons_are_shown_unchanged_and_blank_is_null(): void
    {
        $this->assertSame('Gemini 500', SafeFailureReason::forDisplay('Gemini 500'));
        $this->assertSame(ProcessLectureJob::TIMEOUT_FAILURE_REASON, SafeFailureReason::forDisplay(ProcessLectureJob::TIMEOUT_FAILURE_REASON));
        $this->assertNull(SafeFailureReason::forDisplay(null));
        $this->assertNull(SafeFailureReason::forDisplay('   '));
        $this->assertSame(SafeFailureReason::GENERIC, SafeFailureReason::forDisplay(str_repeat('x ', 200)));
        $this->assertSame(SafeFailureReason::GENERIC, SafeFailureReason::forDisplay('see https://example.com/x?key=1'));
    }
}
