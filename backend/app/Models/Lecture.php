<?php

namespace App\Models;

use App\Enums\LectureStatus;
use App\Support\SafeFailureReason;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

class Lecture extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * Removing a lecture archives it. The row, its audio and its transcript stay
     * put; every normal query hides it through the soft-delete scope.
     */
    public const DELETED_AT = 'archived_at';

    protected $fillable = [
        'user_id', 'course_id', 'book_id', 'title', 'lecture_no', 'language',
        'use_course_context', 'audio_path', 'audio_mime', 'audio_size', 'audio_sha256', 'drive_file_id',
        'duration_seconds', 'status', 'failure_reason',
        'progress', 'progress_stage', 'processing_started_at', 'heartbeat_at',
        // CM-B5: document-based summary sources
        'source_type', 'document_path',
    ];

    protected function casts(): array
    {
        return [
            'status' => LectureStatus::class,
            'lecture_no' => 'integer',
            'use_course_context' => 'boolean',
            'duration_seconds' => 'integer',
            'audio_size' => 'integer',
            'progress' => 'integer',
            'processing_started_at' => 'datetime',
            'heartbeat_at' => 'datetime',
            'archived_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class);
    }

    public function summary(): HasOne
    {
        return $this->hasOne(Summary::class);
    }

    public function flashcardDeck(): HasOne
    {
        return $this->hasOne(FlashcardDeck::class);
    }

    public function aiRequests(): HasMany
    {
        return $this->hasMany(AiRequest::class);
    }

    public function getAudioUrl(): string
    {
        return Storage::disk('private')->url($this->audio_path);
    }

    /**
     * A worker that has not checked in for this long is presumed dead.
     *
     * Deliberately equal to ProcessLectureJob::$timeout. The pipeline only
     * heartbeats between stages, and transcribing a long lecture is a single
     * uninterrupted stage, so any shorter window would flag healthy jobs as
     * stalled. Tightening this needs heartbeats inside the transcribe loop.
     */
    public const HEARTBEAT_TIMEOUT_SECONDS = 1800;

    public const RETRYING_AFTER_PROVIDER_OUTAGE = 'AI provider is busy. Retrying shortly.';

    /** Where each stage lands on a 0-100 bar. */
    public const STAGE_PROGRESS = [
        'uploaded' => 0,
        'queued' => 5,
        'transcribing' => 20,
        'transcribed' => 55,
        'summarizing' => 65,
        'summarized' => 85,
        'flashcards' => 92,
        'ready' => 100,
    ];

    /** Records a step so the UI can show real movement, not a guess. */
    public function reportProgress(string $stage): void
    {
        $this->update([
            'progress' => self::STAGE_PROGRESS[$stage] ?? $this->progress,
            'progress_stage' => $stage,
            'heartbeat_at' => now(),
        ]);
    }

    /** True while a worker is demonstrably still on this lecture. */
    public function isWorkerAlive(): bool
    {
        return $this->heartbeat_at !== null
            && $this->heartbeat_at->gt(now()->subSeconds(self::HEARTBEAT_TIMEOUT_SECONDS));
    }

    /**
     * What is actually happening, as opposed to what `status` claims.
     *
     * running  — a worker checked in recently
     * waiting  — sitting in the queue, nothing has picked it up yet
     * stalled  — started, then the worker went away
     * failed / ready — terminal
     */
    public function processingState(): string
    {
        return match (true) {
            $this->status === LectureStatus::Ready => 'ready',
            $this->status === LectureStatus::Failed => 'failed',
            in_array($this->status, [LectureStatus::Transcribing, LectureStatus::Summarizing], true) => $this->isWorkerAlive() ? 'running' : 'stalled',
            default => 'waiting',
        };
    }

    public function isWaitingForProviderRetry(): bool
    {
        return $this->status === LectureStatus::Queued
            && $this->failure_reason === self::RETRYING_AFTER_PROVIDER_OUTAGE;
    }

    public function failedBecauseRetryableProviderOutage(): bool
    {
        if ($this->status !== LectureStatus::Failed || ! $this->failure_reason) {
            return false;
        }

        $reason = strtolower($this->failure_reason);

        foreach ([
            '"code": 503',
            '"code":503',
            '"status": "unavailable"',
            '"status":"unavailable"',
            'currently experiencing high demand',
            'quota exhausted',
            'rate limit',
            'rate-limited',
            'too many requests',
            'transcription returned empty text',
            'no longer available to new users',
            'use models/gemini-3.6-flash',
        ] as $signal) {
            if (str_contains($reason, $signal)) {
                return true;
            }
        }

        return preg_match('/\b(429|503)\b/', $reason) === 1
            && (str_contains($reason, 'gemini') || str_contains($reason, 'ai provider'));
    }

    /** Best-effort completion percentage for the progress bar. */
    public function progressPercent(): int
    {
        if ($this->status === LectureStatus::Ready) {
            return 100;
        }

        return (int) max(
            $this->progress ?? 0,
            self::STAGE_PROGRESS[$this->status->value] ?? 0,
        );
    }

    public function getProgressHint(): string
    {
        return match ($this->status) {
            LectureStatus::Uploaded => 'File uploaded, waiting in queue',
            LectureStatus::Queued => $this->isWaitingForProviderRetry()
                ? self::RETRYING_AFTER_PROVIDER_OUTAGE
                : 'In queue for processing',
            LectureStatus::Transcribing => 'Transcribing audio...',
            LectureStatus::Summarizing => 'Generating summary...',
            LectureStatus::Ready => 'Ready',
            LectureStatus::Failed => 'Failed: '.$this->safeFailureReason(),
        };
    }

    /** The failure text a student may see; raw provider or system detail never leaves the server. */
    public function safeFailureReason(): ?string
    {
        return SafeFailureReason::forDisplay($this->failure_reason);
    }
}
