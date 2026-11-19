<?php

namespace App\Http\Resources;

use App\Services\LectureRetry;
use App\Support\LectureFailure;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LectureResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $retry = app(LectureRetry::class);

        return [
            'id' => $this->id,
            'course_id' => $this->course_id,
            'book_id' => $this->book_id,
            'title' => $this->title,
            'lecture_no' => $this->lecture_no,
            'language' => $this->language,
            'use_course_context' => $this->use_course_context,
            'audio_size' => $this->audio_size,
            'audio_mime' => $this->audio_mime,
            'duration_seconds' => $this->duration_seconds,
            'status' => $this->status->value,
            'failure_reason' => $this->resource->safeFailureReason(),
            // Stable code for the UI to translate; failure_reason stays for logs/compat.
            'failure_code' => LectureFailure::code($this->failure_reason),
            'progress_hint' => $this->resource->getProgressHint(),
            'progress' => $this->resource->progressPercent(),
            'progress_stage' => $this->progress_stage,
            // running | waiting | stalled | failed | ready — what is *actually*
            // happening, which `status` on its own cannot say.
            'processing_state' => $this->resource->processingState(),
            'started_at' => optional($this->processing_started_at)->toIso8601String(),
            'heartbeat_at' => optional($this->heartbeat_at)->toIso8601String(),
            'summary_id' => $this->when($this->status->value === 'ready', fn () => $this->summary?->id),
            // Lets the UI offer "Continue" only where it would actually work.
            'can_retry' => $retry->canRetry($this->resource),
            'retry_blocked_reason' => $retry->blockReason($this->resource),
            'created_at' => $this->created_at,
        ];
    }
}
