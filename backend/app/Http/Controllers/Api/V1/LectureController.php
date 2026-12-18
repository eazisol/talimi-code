<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\LectureStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreLectureRequest;
use App\Http\Resources\LectureResource;
use App\Jobs\ProcessLectureJob;
use App\Models\Lecture;
use App\Services\LectureIntake;
use App\Services\LectureRetry;
use App\Services\QueueHealth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class LectureController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = $request->user()
            ->lectures()
            ->with(['course', 'summary'])
            ->orderBy('created_at', 'desc');

        if ($request->has('course_id')) {
            $query->where('course_id', $request->course_id);
        }

        $lectures = $query->get();

        return response()->json([
            'data' => LectureResource::collection($lectures),
        ]);
    }

    public function store(StoreLectureRequest $request, LectureIntake $intake): JsonResponse
    {
        $lecture = $intake->create($request->user(), $request->file('audio'), [
            'course_id' => $request->course_id,
            'course_name' => $request->course_name,
            'book_id' => $request->book_id,
            'title' => $request->title,
            'lecture_no' => $request->lecture_no,
            'language' => $request->language,
            'use_course_context' => $request->boolean('use_course_context', true),
            'duration_seconds' => $request->input('duration_seconds'),
        ]);

        return response()->json($intake->createdResponse($lecture), 201);
    }

    /** A short-lived signed URL to the owner's own recording (used by clickable summary timestamps). */
    public function audioLink(Request $request, int $id): JsonResponse
    {
        $lecture = $request->user()->lectures()->findOrFail($id);
        if (! $lecture->audio_path || ! \Illuminate\Support\Facades\Storage::disk('private')->exists($lecture->audio_path)) {
            return response()->json(['message' => 'No recording available'], 404);
        }
        $expires = now()->addMinutes(30);

        return response()->json([
            'url' => \Illuminate\Support\Facades\URL::temporarySignedRoute('lecture.audio', $expires, ['lecture' => $lecture->id], absolute: true),
            'expires_at' => $expires->toIso8601String(),
        ]);
    }

    /** Signed, expiring stream of the recording (Range requests supported). */
    public function audio(Request $request, int $lecture)
    {
        $l = \App\Models\Lecture::findOrFail($lecture);
        abort_unless($l->audio_path && \Illuminate\Support\Facades\Storage::disk('private')->exists($l->audio_path), 404);

        return response()->file(\Illuminate\Support\Facades\Storage::disk('private')->path($l->audio_path), [
            'Content-Type' => $l->audio_mime ?: 'audio/mpeg',
            'Cache-Control' => 'private, max-age=0',
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $lecture = $request->user()
            ->lectures()
            ->with(['course', 'book', 'summary'])
            ->findOrFail($id);

        $this->rescueFailedProviderOutage($lecture);
        $this->rescueStaleProviderRetry($lecture);
        $this->rescueQueuedLectureIfStalled($lecture);

        return response()->json([
            'lecture' => new LectureResource($lecture),
            'status' => $lecture->status->value,
            'progress_hint' => $lecture->getProgressHint(),
            'summary_id' => $lecture->summary?->id,
        ]);
    }

    /**
     * Archives the recording rather than destroying it.
     *
     * The row and its audio stay in place — a support request can still recover
     * the file, and the upload history behind billing stays intact — while the
     * lecture and any summary hanging off it drop out of every student-facing
     * query through the soft-delete scope.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $lecture = $request->user()->lectures()->findOrFail($id);

        $lecture->delete();

        return response()->json([
            'message' => 'Recording removed',
            'archived_at' => $lecture->fresh()?->archived_at?->toIso8601String(),
        ]);
    }

    /**
     * Continue processing a lecture that never produced a summary. Available to
     * the owner, and to an admin for any lecture.
     */
    public function retry(Request $request, int $id, LectureRetry $retry): JsonResponse
    {
        $user = $request->user();

        $lecture = $user->role === 'admin'
            ? Lecture::with('summary')->findOrFail($id)
            : $user->lectures()->with('summary')->findOrFail($id);

        $lecture = $retry->retry($lecture, $user->id);

        return response()->json([
            'message' => 'Processing restarted',
            'lecture' => new LectureResource($lecture),
            'status' => $lecture->status->value,
            'progress_hint' => $lecture->getProgressHint(),
        ]);
    }

    private function rescueQueuedLectureIfStalled(Lecture $lecture): void
    {
        if (
            $lecture->status !== LectureStatus::Queued ||
            $lecture->summary ||
            $lecture->isWaitingForProviderRetry()
        ) {
            return;
        }

        $rescueAfter = (int) config('services.lectures.rescue_queued_after', 45);
        if ($rescueAfter <= 0 || $lecture->updated_at->gt(now()->subSeconds($rescueAfter))) {
            return;
        }

        $queue = app(QueueHealth::class);
        if (! $queue->mayRescueStalledLectureViaQueue()) {
            Log::info('Skipping stalled lecture rescue: queue not starved and rescue is queue-only', [
                'lecture_id' => $lecture->id,
                'queued_seconds' => $lecture->updated_at->diffInSeconds(now()),
                'queue' => $queue->snapshot(),
            ]);

            return;
        }

        Log::warning('Rescuing stalled queued lecture via queue dispatch', [
            'lecture_id' => $lecture->id,
            'queued_seconds' => $lecture->updated_at->diffInSeconds(now()),
        ]);

        // Only one poll may win this claim. Without it every status poll while the
        // worker is down queues another job for the same lecture.
        if (! $this->claimRescue($lecture, $rescueAfter)) {
            return;
        }

        // Never ProcessLectureJob::dispatchAfterResponse — IIS/PHP-FPM cannot safely
        // run the heavy pipeline in the web request after the response is sent.
        ProcessLectureJob::dispatch($lecture->withoutRelations());
    }

    /**
     * Compare-and-set on updated_at: succeeds for exactly one caller per rescue
     * window, so concurrent or repeated polls cannot each dispatch a job.
     */
    private function claimRescue(Lecture $lecture, int $afterSeconds): bool
    {
        return Lecture::whereKey($lecture->id)
            ->where('status', LectureStatus::Queued->value)
            ->where('updated_at', '<=', now()->subSeconds($afterSeconds))
            ->update(['updated_at' => now()]) === 1;
    }

    private function rescueStaleProviderRetry(Lecture $lecture): void
    {
        if (
            ! $lecture->isWaitingForProviderRetry() ||
            $lecture->summary ||
            ! $lecture->audio_path
        ) {
            return;
        }

        $rescueAfter = ProcessLectureJob::PROVIDER_OUTAGE_RETRY_DELAY_SECONDS
            + (int) config('services.lectures.rescue_queued_after', 45);

        if ($lecture->updated_at->gt(now()->subSeconds($rescueAfter))) {
            return;
        }

        $queue = app(QueueHealth::class);
        if (! $queue->mayRescueStalledLectureViaQueue()) {
            Log::info('Skipping stale provider-retry rescue: queue not starved and rescue is queue-only', [
                'lecture_id' => $lecture->id,
                'queued_seconds' => $lecture->updated_at->diffInSeconds(now()),
                'queue' => $queue->snapshot(),
            ]);

            return;
        }

        Log::warning('Rescuing stale queued lecture after provider outage retry was missed via queue dispatch', [
            'lecture_id' => $lecture->id,
            'queued_seconds' => $lecture->updated_at->diffInSeconds(now()),
        ]);

        if (! $this->claimRescue($lecture, $rescueAfter)) {
            return;
        }

        ProcessLectureJob::dispatch($lecture->withoutRelations());

        $lecture->refresh();
    }

    private function rescueFailedProviderOutage(Lecture $lecture): void
    {
        if (
            $lecture->summary ||
            ! $lecture->audio_path ||
            ! $lecture->failedBecauseRetryableProviderOutage()
        ) {
            return;
        }

        Log::warning('Rescheduling failed lecture after retryable AI provider outage', [
            'lecture_id' => $lecture->id,
            'failure_reason' => $lecture->failure_reason,
            'delay_seconds' => ProcessLectureJob::PROVIDER_OUTAGE_RETRY_DELAY_SECONDS,
        ]);

        $claimed = Lecture::whereKey($lecture->id)
            ->where('status', LectureStatus::Failed->value)
            ->update([
                'status' => LectureStatus::Queued->value,
                'failure_reason' => Lecture::RETRYING_AFTER_PROVIDER_OUTAGE,
                'progress' => Lecture::STAGE_PROGRESS['queued'],
                'progress_stage' => 'queued',
                'processing_started_at' => null,
                'heartbeat_at' => null,
                'updated_at' => now(),
            ]);

        if ($claimed !== 1) {
            $lecture->refresh();

            return;
        }

        ProcessLectureJob::dispatch($lecture->fresh()->withoutRelations())
            ->delay(ProcessLectureJob::PROVIDER_OUTAGE_RETRY_DELAY_SECONDS);

        $lecture->refresh();
    }
}
