<?php

namespace App\Jobs;

use App\Enums\LectureStatus;
use App\Exceptions\AiRateLimitedException;
use App\Exceptions\AiRequestFailedException;
use App\Models\Flashcard;
use App\Models\FlashcardDeck;
use App\Models\Lecture;
use App\Models\Summary;
use App\Services\AiService;
use App\Services\MarkdownService;
use App\Services\NotificationService;
use App\Services\StudyActivityService;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\SerializesModels;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProcessLectureJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 60;

    public const PROVIDER_OUTAGE_RETRY_DELAY_SECONDS = 300;

    /**
     * Transcribing a full-length lecture can run for many minutes, so the
     * worker must not reclaim the job mid-flight.
     */
    public int $timeout = 1800;

    /**
     * A timed-out attempt is killed mid-stage and leaves the lecture in
     * Transcribing/Summarizing. A further queue attempt would then be skipped by
     * claimLectureForProcessing() ("processing already started"), so retrying it
     * only burns attempts while the lecture looks stuck. Failing straight away
     * runs failed(), which marks the lecture Failed (retryable via LectureRetry)
     * and notifies the owner. Every queue connection's retry_after must stay above
     * $timeout for this to hold (see QueueAndRealtimeConfigTest).
     */
    public bool $failOnTimeout = true;

    public const TIMEOUT_FAILURE_REASON = 'Processing took too long and was stopped. You can retry this lecture.';

    public function __construct(
        public Lecture $lecture
    ) {}

    public function handle(AiService $ai, NotificationService $notifications, ?StudyActivityService $activity = null): void
    {
        $activity ??= app(StudyActivityService::class);

        if (! $this->claimLectureForProcessing()) {
            return;
        }

        Log::info('Processing lecture', ['lecture_id' => $this->lecture->id]);

        try {
            // Step 1: Transcribe
            $this->lecture->reportProgress('transcribing');
            $transcript = $ai->transcribe($this->lecture->loadMissing('course'));

            if (empty($transcript)) {
                throw new \Exception('Empty transcript received');
            }

            $this->lecture->reportProgress('transcribed');

            // Step 2: Summarize
            $this->lecture->update(['status' => LectureStatus::Summarizing]);
            $this->lecture->reportProgress('summarizing');

            $summaryData = $ai->summarize($this->lecture, $transcript);
            $this->lecture->reportProgress('summarized');

            // Step 3: Create summary
            $markdownContent = $summaryData['content'];
            $summary = Summary::create([
                'lecture_id' => $this->lecture->id,
                'title' => $this->lecture->title,
                'content_markdown' => $markdownContent,
                'content_html' => MarkdownService::toHtml($markdownContent),
                'transcript' => $transcript,
                'language' => $this->lecture->language,
                'tokens_used' => $summaryData['tokens_used'],
                'model' => $summaryData['model'],
            ]);

            // A summarized lecture counts as study time for the streak and weekly goal.
            $activity->record(
                $this->lecture->user_id,
                max(StudyActivityService::MIN_LECTURE_SECONDS, (int) $this->lecture->duration_seconds),
            );


            // Step 4: Generate flashcards
            $this->lecture->reportProgress('flashcards');
            $flashcards = $ai->generateFlashcards($this->lecture, $transcript);

            DB::transaction(function () use ($flashcards, $summary) {
                $deck = FlashcardDeck::create([
                    'user_id' => $this->lecture->user_id,
                    'course_id' => $this->lecture->course_id,
                    'lecture_id' => $this->lecture->id,
                    'name' => $this->lecture->title.' - Flashcards',
                ]);

                foreach ($flashcards as $card) {
                    Flashcard::create([
                        'deck_id' => $deck->id,
                        'front' => $card['front'],
                        'back' => $card['back'],
                        'source_summary_id' => $summary->id,
                    ]);
                }
            });

            // Step 5: Mark as ready
            $this->lecture->update(['status' => LectureStatus::Ready]);
            $this->lecture->reportProgress('ready');
            $notifications->lectureReady($this->lecture->fresh(['summary']) ?? $this->lecture, $summary);

            Log::info('Lecture processed successfully', [
                'lecture_id' => $this->lecture->id,
                'summary_id' => $summary->id,
            ]);

        } catch (AiRateLimitedException $e) {
            $this->markProviderRetryPending($e);

            if (! $this->hasBuiltInRetriesRemaining()) {
                $this->dispatchProviderRetry($e);

                return;
            }

            throw $e;
        } catch (\Throwable $e) {
            Log::error('Lecture processing failed', [
                'lecture_id' => $this->lecture->id,
                'error' => $e->getMessage(),
            ]);

            $this->lecture->update([
                'status' => LectureStatus::Failed,
                'failure_reason' => $e->getMessage(),
            ]);

            // A retired model, a blocked prompt or a rejected file fails the same way every
            // time. Retrying re-sends the whole recording, so three attempts triple the
            // token bill for a result that cannot change. Only rate limits and transient
            // overload (AiRateLimitedException) are worth another go.
            // AiRateLimitedException extends AiRequestFailedException, so exclude it explicitly.
            if ($e instanceof AiRequestFailedException && ! $e instanceof AiRateLimitedException) {
                $this->fail($e);

                return;
            }

            throw $e;
        }
    }

    public function failed(\Throwable $exception): void
    {
        if ($this->shouldRescheduleProviderRetry($exception)) {
            $this->markProviderRetryPending($exception);
            $this->dispatchProviderRetry($exception);

            return;
        }

        Log::error('ProcessLectureJob permanently failed', [
            'lecture_id' => $this->lecture->id,
            'error' => $exception->getMessage(),
        ]);

        // Only say "max retries" when attempts were actually exhausted; a deterministic
        // failure stops on the first try and its own message is the useful one.
        $reason = match (true) {
            // The framework message ("App\Jobs\ProcessLectureJob has timed out.") is
            // shown to the student, so give them something they can act on.
            $exception instanceof TimeoutExceededException => self::TIMEOUT_FAILURE_REASON,
            $this->attempts() >= $this->tries => 'Max retries exceeded: '.$exception->getMessage(),
            default => $exception->getMessage(),
        };

        $this->lecture->update([
            'status' => LectureStatus::Failed,
            'failure_reason' => $reason,
        ]);

        app(NotificationService::class)->lectureFailed($this->lecture->fresh() ?? $this->lecture);
    }

    private function claimLectureForProcessing(): bool
    {
        // fresh() deliberately ignores global scopes, so an archived lecture comes
        // back here and has to be checked for explicitly.
        $this->lecture = $this->lecture->fresh(['course', 'summary']);

        if (! $this->lecture) {
            return false;
        }

        if ($this->lecture->trashed()) {
            Log::info('Skipping archived lecture job', ['lecture_id' => $this->lecture->id]);

            return false;
        }

        if ($this->lecture->summary || $this->lecture->status === LectureStatus::Ready) {
            Log::info('Skipping already processed lecture job', [
                'lecture_id' => $this->lecture->id,
                'status' => $this->lecture->status->value,
            ]);

            return false;
        }

        if (in_array($this->lecture->status, [LectureStatus::Uploaded, LectureStatus::Queued], true)) {
            $claimed = Lecture::whereKey($this->lecture->id)
                ->whereIn('status', [LectureStatus::Uploaded->value, LectureStatus::Queued->value])
                ->update([
                    'status' => LectureStatus::Transcribing,
                    'failure_reason' => null,
                    'progress' => Lecture::STAGE_PROGRESS['transcribing'],
                    'progress_stage' => 'transcribing',
                    'processing_started_at' => now(),
                    'heartbeat_at' => now(),
                    'updated_at' => now(),
                ]);

            if (! $claimed) {
                Log::info('Skipping lecture job because another worker claimed it', [
                    'lecture_id' => $this->lecture->id,
                ]);

                return false;
            }

            $this->lecture = $this->lecture->fresh(['course', 'summary']);

            return true;
        }

        if ($this->lecture->status === LectureStatus::Failed && $this->attempts() > 1) {
            $this->lecture->update([
                'status' => LectureStatus::Transcribing,
                'failure_reason' => null,
                'progress' => Lecture::STAGE_PROGRESS['transcribing'],
                'progress_stage' => 'transcribing',
                'processing_started_at' => now(),
                'heartbeat_at' => now(),
            ]);

            $this->lecture = $this->lecture->fresh(['course', 'summary']);

            return true;
        }

        Log::info('Skipping lecture job because processing already started', [
            'lecture_id' => $this->lecture->id,
            'status' => $this->lecture->status->value,
        ]);

        return false;
    }

    private function hasBuiltInRetriesRemaining(): bool
    {
        return $this->tries <= 0 || $this->attempts() < $this->tries;
    }

    private function shouldRescheduleProviderRetry(\Throwable $exception): bool
    {
        if ($exception instanceof AiRateLimitedException) {
            return true;
        }

        return $exception instanceof MaxAttemptsExceededException
            && ($this->lecture->fresh()?->isWaitingForProviderRetry() ?? false);
    }

    private function markProviderRetryPending(\Throwable $exception): void
    {
        $this->lecture = $this->lecture->fresh(['course', 'summary']) ?? $this->lecture;

        if ($this->lecture->summary || $this->lecture->status === LectureStatus::Ready) {
            return;
        }

        Log::warning('Lecture processing hit a retryable AI provider outage', [
            'lecture_id' => $this->lecture->id,
            'attempt' => $this->attempts(),
            'max_attempts' => $this->tries,
            'error' => $exception->getMessage(),
        ]);

        $this->lecture->update([
            'status' => LectureStatus::Queued,
            'failure_reason' => Lecture::RETRYING_AFTER_PROVIDER_OUTAGE,
            'progress' => Lecture::STAGE_PROGRESS['queued'],
            'progress_stage' => 'queued',
            'processing_started_at' => null,
            'heartbeat_at' => null,
        ]);

        $this->lecture = $this->lecture->fresh(['course', 'summary']) ?? $this->lecture;
    }

    private function dispatchProviderRetry(\Throwable $exception): void
    {
        $this->lecture = $this->lecture->fresh(['course', 'summary']) ?? $this->lecture;

        if ($this->lecture->summary || $this->lecture->status === LectureStatus::Ready) {
            return;
        }

        Log::warning('Rescheduling lecture processing after retryable AI provider outage', [
            'lecture_id' => $this->lecture->id,
            'delay_seconds' => self::PROVIDER_OUTAGE_RETRY_DELAY_SECONDS,
            'error' => $exception->getMessage(),
        ]);

        self::dispatch($this->lecture->withoutRelations())
            ->delay(self::PROVIDER_OUTAGE_RETRY_DELAY_SECONDS);
    }
}
