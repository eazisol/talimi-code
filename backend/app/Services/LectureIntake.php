<?php

namespace App\Services;

use App\Enums\LectureStatus;
use App\Http\Resources\LectureResource;
use App\Jobs\ProcessLectureJob;
use App\Models\Lecture;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Shared path for turning an uploaded audio file into a queued lecture, used by both
 * the single-request upload and the chunked upload's completion step.
 */
class LectureIntake
{
    /** Longest lecture a free account may upload, unless the plan says otherwise. */
    public const FREE_PLAN_MAX_MINUTES = 120;

    public function __construct(
        private readonly FileService $fileService,
        private readonly NotificationService $notifications,
        private readonly AudioDurationProbe $durationProbe,
        private readonly UploadQuota $quota,
    ) {
    }

    /**
     * Longest lecture the user's plan allows, in minutes. -1 means unlimited.
     * Plans seeded before this feature existed fall back to the free-plan cap.
     */
    public function maxLectureMinutes(User $user): int
    {
        $plan = $user->currentPlan();
        $configured = $plan?->features['max_lecture_minutes'] ?? null;

        if (is_numeric($configured)) {
            return (int) $configured;
        }

        return ($plan?->code ?? 'free') === 'free' ? (int) config('services.lectures.free_max_lecture_minutes', self::FREE_PLAN_MAX_MINUTES) : -1;
    }

    /**
     * Rejects a lecture longer than the plan allows. Unknown lengths are let through
     * unless `services.lectures.reject_unknown_duration` is on (default off), in which
     * case a capped plan refuses a lecture whose length cannot be established.
     */
    public function assertDurationAllowed(User $user, ?int $durationSeconds): void
    {
        $maxMinutes = $this->maxLectureMinutes($user);

        if ($maxMinutes >= 0 && $durationSeconds === null && config('services.lectures.reject_unknown_duration')) {
            throw new HttpResponseException(response()->json([
                'message' => 'We could not read the length of this recording, and your plan limits lecture length. Please upload a standard audio file (for example MP3 or M4A).',
                'code' => 'LECTURE_DURATION_UNKNOWN',
                'max_minutes' => $maxMinutes,
            ], 422));
        }

        if ($maxMinutes < 0 || $durationSeconds === null || $durationSeconds <= $maxMinutes * 60) {
            return;
        }

        throw new HttpResponseException(response()->json([
            'message' => sprintf(
                'This recording is %d minutes long. The %s plan accepts lectures up to %d minutes. Upgrade your plan or upload a shorter recording.',
                (int) ceil($durationSeconds / 60),
                $user->currentPlan()?->name ?? 'Free',
                $maxMinutes,
            ),
            'code' => 'LECTURE_TOO_LONG',
            'duration_seconds' => $durationSeconds,
            'max_minutes' => $maxMinutes,
        ], 422));
    }

    /**
     * Early, non-binding refusal when the student has no upload allowance left (so a big file is not transferred for nothing).
     * The binding reservation happens inside the creating transaction: UploadQuota::reserve().
     */
    public function assertHasQuota(User $user): void
    {
        if (! $this->quota->canUpload($user)) {
            throw $this->quota->exceeded($user);
        }
    }

    /**
     * Rejects a declared upload size the configured transcription provider cannot handle,
     * before the student spends minutes sending the file.
     *
     * OpenAI refuses audio over 25MB, so on that driver a 150MB lecture would transfer
     * perfectly and then fail in the queue. Gemini streams through the Files API and has
     * no such ceiling, so only the app-wide cap applies there.
     */
    public function assertSizeIsTranscribable(int $size): void
    {
        $limit = $this->transcriptionSizeLimit();

        if ($limit > 0 && $size > $limit) {
            throw new HttpResponseException(response()->json([
                'message' => sprintf(
                    'This lecture is %s. The current transcription provider accepts up to %s. Please upload a shorter or compressed recording.',
                    $this->formatBytes($size),
                    $this->formatBytes($limit),
                ),
                'code' => 'FILE_TOO_LARGE',
                'max_bytes' => $limit,
            ], 422));
        }
    }

    /** Effective ceiling for one lecture: the app cap, tightened by the provider's own. */
    private function transcriptionSizeLimit(): int
    {
        $limit = $this->fileService->maxAudioFileSize();

        if (strtolower((string) config('services.summary_model', 'gemini')) === 'openai') {
            $limit = min($limit, (int) config('services.openai.transcribe_max_file_size', 25 * 1024 * 1024));
        }

        return $limit;
    }

    private function formatBytes(int $bytes): string
    {
        return $bytes >= 1024 * 1024
            ? round($bytes / (1024 * 1024)) . ' MB'
            : round($bytes / 1024) . ' KB';
    }

    /** Rejects the request when the audio file is not something we can transcribe. */
    public function assertValidAudio(?UploadedFile $file): void
    {
        if (! $file) {
            throw new HttpResponseException(response()->json([
                'message' => 'Invalid audio file',
                'code' => 'INVALID_FILE',
                'errors' => ['No audio file was received.'],
            ], 422));
        }

        $errors = $this->fileService->validateAudioFile($file);

        if (! empty($errors)) {
            throw new HttpResponseException(response()->json([
                'message' => 'Invalid audio file',
                'code' => 'INVALID_FILE',
                'errors' => $errors,
            ], 422));
        }
    }

    /**
     * Stores the audio, creates the lecture row, bumps usage and queues processing.
     *
     * @param  array{course_id?:mixed, course_name?:?string, book_id?:mixed, title?:?string, lecture_no?:mixed, language?:?string, use_course_context?:bool, duration_seconds?:mixed}  $attributes
     */
    public function create(User $user, UploadedFile $file, array $attributes): Lecture
    {
        $this->assertValidAudio($file);

        // The same file submitted twice within a couple of minutes (double click, retry after a timeout) is one lecture.
        $hash = $this->hashOf($file);
        if ($hash !== null) {
            $existing = Lecture::where('user_id', $user->id)->where('audio_sha256', $hash)
                ->where('created_at', '>=', now()->subMinutes(2))->latest('id')->first();
            if ($existing) {
                return $existing;
            }
        }

        $this->assertHasQuota($user);

        // Measure the file itself; only fall back to what the client reported when
        // the container carries no timing (some browser-recorded WebM files).
        $declared = is_numeric($attributes['duration_seconds'] ?? null) ? (int) $attributes['duration_seconds'] : null;
        $durationSeconds = $this->durationProbe->seconds($file) ?? ($declared > 0 ? $declared : null);
        $this->assertDurationAllowed($user, $durationSeconds);

        $stored = null;

        try {
            return DB::transaction(function () use ($user, $file, $attributes, $durationSeconds, $hash, &$stored) {
                // A retry after a MySQL deadlock runs this closure again: remove the file the rolled-back attempt stored.
                if ($stored) {
                    $this->fileService->deleteFile($stored);
                    $stored = null;
                }

                $courseId = $attributes['course_id'] ?? null;
                $courseName = $attributes['course_name'] ?? null;

                if (! $courseId && $courseName) {
                    $courseId = $user->courses()->firstOrCreate(
                        ['name' => $courseName],
                        ['color' => '#6366f1']
                    )->id;
                }

                $fileData = $this->fileService->storeAudioFile($file);
                $stored = $fileData['path'] ?? null;
                $lectureNo = (int) ($attributes['lecture_no'] ?? 1);

                $lecture = Lecture::create([
                    'user_id' => $user->id,
                    'course_id' => $courseId,
                    'book_id' => $attributes['book_id'] ?? null,
                    'title' => $attributes['title'] ?? "Lecture {$lectureNo}",
                    'lecture_no' => $lectureNo,
                    'language' => self::normalizeLanguage($attributes['language'] ?? null),
                    'use_course_context' => $attributes['use_course_context'] ?? true,
                    'duration_seconds' => $durationSeconds,
                    'audio_path' => $fileData['path'],
                    'audio_mime' => $fileData['mime'],
                    'audio_size' => $fileData['size'],
                    'audio_sha256' => $hash,
                    'drive_file_id' => $attributes['drive_file_id'] ?? null,
                    'status' => LectureStatus::Queued,
                ]);

                // Binding, atomic reservation of one allowance (weekly slot on Free, monthly counter on the other plans).
                $this->quota->reserve($user, $lecture);

                // Dispatch after commit so workers never pick up a lecture row before
                // the upload transaction is visible.
                ProcessLectureJob::dispatch($lecture)->afterCommit();
                DB::afterCommit(fn () => $this->notifications->lectureUploaded($lecture->withoutRelations()));

                return $lecture;
            }, 3); // MySQL picks one of two simultaneous reservations as a deadlock victim: retry, so the loser gets the clean "allowance used" answer
        } catch (\Throwable $e) {
            // The allowance was refused (or anything else failed): the transaction rolled back, so remove the stored file too.
            if ($stored) {
                $this->fileService->deleteFile($stored);
            }

            throw $e;
        }
    }

    private function hashOf(UploadedFile $file): ?string
    {
        $path = $file->getRealPath();

        return $path && is_file($path) ? (hash_file('sha256', $path) ?: null) : null;
    }

    /**
     * Known codes stay as codes; anything else is a language name the student
     * typed, kept as plain trimmed text for the AI prompt.
     */
    public static function normalizeLanguage(?string $language): string
    {
        $language = trim((string) $language);

        if ($language === '') {
            return 'auto';
        }

        $lower = mb_strtolower($language);

        if (in_array($lower, self::LANGUAGE_CODES, true)) {
            return $lower;
        }

        return mb_substr($language, 0, 64);
    }

    public const LANGUAGE_CODES = ['auto', 'en', 'he', 'ar', 'fr', 'es'];

    /** Validation rule shared by both upload endpoints. */
    public const LANGUAGE_RULE = 'nullable|string|max:64|regex:/^[\p{L}\p{M}\s\-\']+$/u';

    /** The response shape both upload endpoints return on success. */
    public function createdResponse(Lecture $lecture): array
    {
        return [
            'message' => 'Lecture uploaded and queued for processing',
            'lecture' => new LectureResource($lecture->load(['course', 'summary'])),
        ];
    }
}
