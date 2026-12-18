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
use App\Support\SafeFailureReason;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\SerializesModels;
use App\Exceptions\TranscriptionBudgetReachedException;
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

    public const PROVIDER_UNREACHABLE_REASON = 'AI provider could not be reached. Please retry later.';

    public const PROVIDER_STILL_DOWN_REASON = 'AI provider stayed unavailable. Please retry later.';

    public function __construct(
        public Lecture $lecture,
        /** How many 5-minute provider-outage re-queues this chain has already used. */
        public int $outageReschedules = 0,
    ) {}

    public function handle(AiService $ai, NotificationService $notifications, ?StudyActivityService $activity = null): void
    {
        $activity ??= app(StudyActivityService::class);

        if (! $this->claimLectureForProcessing()) {
            return;
        }

        Log::info('Processing lecture', ['lecture_id' => $this->lecture->id]);

        try {
            $summary = $this->lecture->summary;
            $transcript = is_string($summary?->transcript) ? $summary->transcript : null;

            // CM-B5: Determine whether this is an audio or document-based lecture.
            $sourceType = (string) ($this->lecture->source_type ?? 'audio');
            $isDocumentSource = in_array($sourceType, ['pdf', 'text', 'manual'], true);

            // Fresh run: transcribe + summarize. Resume path keeps an existing summary
            // (e.g. Failed after flashcards) and only finishes the remaining steps.
            if (! $summary) {
                if ($isDocumentSource) {
                    // CM-B5: Document path — skip audio transcription; extract text from the document.
                    $this->lecture->reportProgress('transcribing'); // reuse stage label for compatibility
                    $transcript = $ai->extractFromDocument($this->lecture->loadMissing('course'));
                } else {
                    $this->lecture->reportProgress('transcribing');
                    $transcript = $ai->transcribe($this->lecture->loadMissing('course'));
                }

                if (empty($transcript)) {
                    throw new \Exception(SafeFailureReason::EMPTY_TRANSCRIPT);
                }

                $this->lecture->reportProgress('transcribed');

                $this->lecture->update(['status' => LectureStatus::Summarizing]);
                $this->lecture->reportProgress('summarizing');

                // Structured pipeline when an administrator turned it on (Platform Settings), else the unchanged single call.
                $pipelineMode = (string) config('ai_pipeline.mode', 'off');
                $summaryData = in_array($pipelineMode, ['review', 'study', 'full'], true)
                    ? app(\App\Services\SummaryPipeline\SummaryPipeline::class, ['ai' => $ai])->run($this->lecture, $transcript, $pipelineMode)
                    : $ai->summarize($this->lecture, $transcript);
                $this->lecture->reportProgress('summarized');

                $markdownContent = $summaryData['content'];
                $summary = Summary::create([
                    'lecture_id' => $this->lecture->id,
                    'title' => $this->lecture->title,
                    'content_markdown' => $markdownContent,
                    'content_html' => MarkdownService::toHtml($markdownContent, in_array($this->lecture->language, ['ar', 'he'], true)),
                    'transcript' => $transcript,
                    'language' => $this->lecture->language,
                    'tokens_used' => $summaryData['tokens_used'],
                    'model' => $summaryData['model'],
                ]);

                // A summarized lecture counts as study time for the streak and weekly goal.
                // Document-based sources have no audio duration; use the minimum credit.
                $activity->record(
                    $this->lecture->user_id,
                    max(StudyActivityService::MIN_LECTURE_SECONDS, (int) $this->lecture->duration_seconds),
                );
            }

            if (empty($transcript)) {
                throw new \Exception(SafeFailureReason::EMPTY_TRANSCRIPT);
            }

            // Flashcards are optional: failure or an empty result must not leave an
            // empty deck, and must not keep a summarized lecture stuck as Failed.
            $this->lecture->reportProgress('flashcards');
            $flashcards = $this->generateFlashcardsSafely($ai, $transcript);

            if ($flashcards !== [] && ! $this->lecture->flashcardDeck) {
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
            } elseif ($flashcards === []) {
                Log::info('Skipping flashcard deck creation; no cards generated', [
                    'lecture_id' => $this->lecture->id,
                ]);
            }

            $this->lecture->update(['status' => LectureStatus::Ready]);
            $this->lecture->reportProgress('ready');
            $notifications->lectureReady($this->lecture->fresh(['summary']) ?? $this->lecture, $summary);

            Log::info('Lecture processed successfully', [
                'lecture_id' => $this->lecture->id,
                'summary_id' => $summary->id,
            ]);

        } catch (TranscriptionBudgetReachedException) {
            // Long recording: this worker used its time budget between two chunks. Not a failure and not an outage: hand the lecture back
            // to the queue and resume at the first unfinished chunk (finished chunks are never re-sent). Every run completes at least
            // one chunk, so this cannot loop without progress, and the 1800 s job timeout is never reached.
            Log::info('Long transcription continues in a new job', ['lecture_id' => $this->lecture->id]);

            $this->lecture->update([
                'status' => LectureStatus::Queued,
                'failure_reason' => null,
                'progress_stage' => 'queued',
                'processing_started_at' => null,
                'heartbeat_at' => now(),
            ]);

            static::dispatch($this->lecture->withoutRelations())->delay(now()->addSeconds(5));

            return;
        } catch (ConnectionException $e) {
            // Timeouts and unreachable hosts are transient, but must stay bounded like a 5xx.
            Log::warning('Lecture processing could not reach the AI provider', [
                'lecture_id' => $this->lecture->id,
                'error' => $e->getMessage(),
            ]);

            $outage = new AiRateLimitedException(self::PROVIDER_UNREACHABLE_REASON, 0, $e);
            $this->markProviderRetryPending($outage);

            if (! $this->hasBuiltInRetriesRemaining()) {
                $this->dispatchProviderRetry($outage);

                return;
            }

            throw $outage;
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
                // The raw message stays in the log above; students only see a safe one.
                'failure_reason' => SafeFailureReason::forThrowable($e),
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
        // The raw message is only logged above; the stored reason is shown to the student.
        $safe = SafeFailureReason::forThrowable($exception);
        $reason = match (true) {
            // The framework message ("App\Jobs\ProcessLectureJob has timed out.") is
            // shown to the student, so give them something they can act on.
            $exception instanceof TimeoutExceededException => self::TIMEOUT_FAILURE_REASON,
            $safe === SafeFailureReason::GENERIC => $safe,
            $this->attempts() >= $this->tries => 'Max retries exceeded: '.$safe,
            default => $safe,
        };

        $this->lecture->update([
            'status' => LectureStatus::Failed,
            'failure_reason' => $reason,
        ]);

        app(NotificationService::class)->lectureFailed($this->lecture->fresh() ?? $this->lecture);
    }

    /**
     * @return array<int, array{front: string, back: string}>
     */
    private function generateFlashcardsSafely(AiService $ai, string $transcript): array
    {
        try {
            $flashcards = $ai->generateFlashcards($this->lecture, $transcript);
        } catch (\Throwable $e) {
            Log::warning('Flashcard generation failed; continuing without a deck', [
                'lecture_id' => $this->lecture->id,
                'error' => $e->getMessage(),
            ]);

            return [];
        }

        if (! is_array($flashcards) || $flashcards === []) {
            return [];
        }

        return array_values(array_filter(
            $flashcards,
            fn ($card) => is_array($card) && filled($card['front'] ?? null) && filled($card['back'] ?? null)
        ));
    }

    private function claimLectureForProcessing(): bool
    {
        // fresh() deliberately ignores global scopes, so an archived lecture comes
        // back here and has to be checked for explicitly.
        $this->lecture = $this->lecture->fresh(['course', 'summary', 'flashcardDeck']);

        if (! $this->lecture) {
            return false;
        }

        if ($this->lecture->trashed()) {
            Log::info('Skipping archived lecture job', ['lecture_id' => $this->lecture->id]);

            return false;
        }

        if ($this->lecture->status === LectureStatus::Ready) {
            Log::info('Skipping already processed lecture job', [
                'lecture_id' => $this->lecture->id,
                'status' => $this->lecture->status->value,
            ]);

            return false;
        }

        // Summary already exists but Ready was never reached (flashcard failure,
        // worker death after Summary::create, or a manual retry). Finish remaining
        // steps without re-transcribing or creating a second summary.
        if ($this->lecture->summary) {
            return $this->claimResumeAfterSummary();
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

            $this->lecture = $this->lecture->fresh(['course', 'summary', 'flashcardDeck']);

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

            $this->lecture = $this->lecture->fresh(['course', 'summary', 'flashcardDeck']);

            return true;
        }

        Log::info('Skipping lecture job because processing already started', [
            'lecture_id' => $this->lecture->id,
            'status' => $this->lecture->status->value,
        ]);

        return false;
    }

    /**
     * Atomically claim a lecture that already has a summary so flashcards / Ready
     * can finish. Refuses in-flight rows still showing a live heartbeat.
     */
    private function claimResumeAfterSummary(): bool
    {
        $resumable = [
            LectureStatus::Uploaded->value,
            LectureStatus::Queued->value,
            LectureStatus::Failed->value,
        ];

        // LectureRetry resets stalled in-flight rows to Queued before dispatch.
        // A worker auto-retry may still see Failed. Never steal a live worker.
        if (in_array($this->lecture->status, [LectureStatus::Transcribing, LectureStatus::Summarizing], true)) {
            Log::info('Skipping lecture job because processing already started', [
                'lecture_id' => $this->lecture->id,
                'status' => $this->lecture->status->value,
                'has_summary' => true,
            ]);

            return false;
        }

        if (! in_array($this->lecture->status->value, $resumable, true)) {
            Log::info('Skipping already processed lecture job', [
                'lecture_id' => $this->lecture->id,
                'status' => $this->lecture->status->value,
                'has_summary' => true,
            ]);

            return false;
        }

        $claimed = Lecture::whereKey($this->lecture->id)
            ->whereIn('status', $resumable)
            ->whereHas('summary')
            ->update([
                'status' => LectureStatus::Summarizing,
                'failure_reason' => null,
                'progress' => Lecture::STAGE_PROGRESS['flashcards'],
                'progress_stage' => 'flashcards',
                'processing_started_at' => now(),
                'heartbeat_at' => now(),
                'updated_at' => now(),
            ]);

        if (! $claimed) {
            Log::info('Skipping lecture job because another worker claimed it', [
                'lecture_id' => $this->lecture->id,
                'has_summary' => true,
            ]);

            return false;
        }

        $this->lecture = $this->lecture->fresh(['course', 'summary', 'flashcardDeck']);

        return (bool) $this->lecture?->summary;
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

        $max = max(0, (int) config('services.ai_limits.provider_outage_max_reschedules', 6));

        if ($this->outageReschedules >= $max) {
            Log::error('AI provider outage outlasted the re-queue limit; failing the lecture', [
                'lecture_id' => $this->lecture->id,
                'reschedules' => $this->outageReschedules,
                'error' => $exception->getMessage(),
            ]);

            $this->lecture->update([
                'status' => LectureStatus::Failed,
                // Deliberately free of the 429/503/"rate limit" wording that makes the GET
                // rescue treat a failure as a retryable outage, so nothing re-queues it again.
                'failure_reason' => $exception->getMessage() === self::PROVIDER_UNREACHABLE_REASON
                    ? self::PROVIDER_UNREACHABLE_REASON
                    : self::PROVIDER_STILL_DOWN_REASON,
                'processing_started_at' => null,
                'heartbeat_at' => null,
            ]);

            app(NotificationService::class)->lectureFailed($this->lecture->fresh() ?? $this->lecture);

            return;
        }

        Log::warning('Rescheduling lecture processing after retryable AI provider outage', [
            'reschedule' => $this->outageReschedules + 1,
            'max_reschedules' => $max,
            'lecture_id' => $this->lecture->id,
            'delay_seconds' => self::PROVIDER_OUTAGE_RETRY_DELAY_SECONDS,
            'error' => $exception->getMessage(),
        ]);

        self::dispatch($this->lecture->withoutRelations(), $this->outageReschedules + 1)
            ->delay(self::PROVIDER_OUTAGE_RETRY_DELAY_SECONDS);
    }
}
