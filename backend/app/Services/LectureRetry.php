<?php

namespace App\Services;

use App\Enums\LectureStatus;
use App\Jobs\ProcessLectureJob;
use App\Models\Lecture;
use App\Models\LectureTranscriptChunk;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Log;

/**
 * Restarts processing for a lecture that never reached Ready.
 *
 * ProcessLectureJob::claimLectureForProcessing() only claims a lecture that is
 * Uploaded or Queued (or Failed on a worker retry, where attempts() > 1). A
 * freshly dispatched job has attempts() === 1, so simply re-dispatching a failed
 * lecture is silently skipped. The status must be reset to Queued first — that
 * is the whole reason this lives in one place.
 *
 * A Failed lecture that already has a Summary is still retryable: the job resumes
 * after the summary (flashcards / Ready) instead of refusing with "already summarized".
 */
class LectureRetry
{
    /** Statuses that mean "started but never finished". */
    private const IN_FLIGHT = [LectureStatus::Transcribing, LectureStatus::Summarizing];

    /** Can this lecture be pushed back through the pipeline right now? */
    public function canRetry(Lecture $lecture): bool
    {
        return $this->blockReason($lecture) === null;
    }

    /** Human-readable reason a retry is refused, or null when it is allowed. */
    public function blockReason(Lecture $lecture): ?string
    {
        $lecture->loadMissing('summary');

        // Ready is the only terminal success. A Summary alone is not enough —
        // flashcards may still be missing and status may still be Failed.
        if ($lecture->status === LectureStatus::Ready) {
            return 'This lecture has already been summarized.';
        }

        if ($lecture->isWaitingForProviderRetry()) {
            return 'Talimi will retry automatically shortly.';
        }

        // Just queued (upload, earlier retry or recovery): a job is already waiting.
        // Re-dispatching now only piles up duplicate jobs for the same lecture.
        if (
            $lecture->status === LectureStatus::Queued
            && $lecture->updated_at !== null
            && $lecture->updated_at->gt(now()->subSeconds(max(1, (int) config('services.lectures.rescue_queued_after', 45))))
        ) {
            return 'This lecture is already waiting in the queue.';
        }

        if (in_array($lecture->status, self::IN_FLIGHT, true) && ! $this->isStalled($lecture)) {
            return 'This lecture is still being processed. Give it a few more minutes.';
        }

        // PDF/text lectures keep their source in document_path and have no audio at all.
        if (! $lecture->audio_path && ! $lecture->document_path && ! $lecture->summary) {
            return 'The original recording is no longer available.';
        }

        return null;
    }

    /**
     * True once a worker has stopped checking in. Uses the lecture's own
     * heartbeat so there is a single definition of "stalled" across the app —
     * `updated_at` moves for unrelated edits and would disagree.
     */
    public function isStalled(Lecture $lecture): bool
    {
        return ! $lecture->isWorkerAlive();
    }

    /**
     * Queues the lecture again. Throws a 422 response when it is not retryable.
     */
    public function retry(Lecture $lecture, ?int $requestedBy = null): Lecture
    {
        if ($reason = $this->blockReason($lecture)) {
            throw new HttpResponseException(response()->json([
                'message' => $reason,
                'code' => 'LECTURE_NOT_RETRYABLE',
                'status' => $lecture->status->value,
            ], 422));
        }

        $previousStatus = $lecture->status->value;

        // Back to Queued so the job's claim check accepts it on the first attempt.
        // Compare-and-set on the status we just validated: two retries (student
        // click, admin click, stalled-recovery command) cannot both dispatch.
        // A stalled row must also still carry the same heartbeat, so a worker
        // that checked in meanwhile is never stolen from.
        $query = Lecture::whereKey($lecture->id)->where('status', $previousStatus);
        if (in_array($lecture->status, self::IN_FLIGHT, true)) {
            $lecture->heartbeat_at === null
                ? $query->whereNull('heartbeat_at')
                : $query->where('heartbeat_at', $lecture->heartbeat_at);
        }

        $claimed = $query->update([
            'status' => LectureStatus::Queued->value,
            'failure_reason' => null,
            'progress' => Lecture::STAGE_PROGRESS['queued'],
            'progress_stage' => 'queued',
            'processing_started_at' => null,
            'heartbeat_at' => null,
            'updated_at' => now(),
        ]);

        if ($claimed !== 1) {
            throw new HttpResponseException(response()->json([
                'message' => 'This lecture was just restarted. Give it a moment.',
                'code' => 'LECTURE_NOT_RETRYABLE',
                'status' => $lecture->fresh()?->status->value ?? $previousStatus,
            ], 422));
        }

        // An explicit retry (the owner's decision) re-opens failed transcription chunks. Finished chunks stay finished and are not re-sent.
        LectureTranscriptChunk::where('lecture_id', $lecture->id)->where('status', LectureTranscriptChunk::FAILED)
            ->update(['status' => LectureTranscriptChunk::PENDING, 'attempts' => 0, 'ambiguous_attempts' => 0, 'failure_code' => null]);

        Log::info('Re-queued lecture processing', [
            'lecture_id' => $lecture->id,
            'previous_status' => $previousStatus,
            'requested_by' => $requestedBy,
            'has_summary' => (bool) $lecture->summary,
        ]);

        ProcessLectureJob::dispatch($lecture->fresh()->withoutRelations());

        return $lecture->fresh();
    }
}
