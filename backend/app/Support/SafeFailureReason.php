<?php

namespace App\Support;

use App\Exceptions\AiRequestFailedException;
use App\Jobs\ProcessLectureJob;
use Illuminate\Queue\TimeoutExceededException;
use Throwable;

/**
 * Decides what failure text a student may see for a failed lecture.
 *
 * Exception messages can carry provider response bodies, SQL, file paths or
 * URLs. Those stay in the server log; the student only ever gets a short,
 * known-safe sentence.
 */
class SafeFailureReason
{
    public const GENERIC = 'Processing failed unexpectedly. You can retry this lecture.';

    public const EMPTY_TRANSCRIPT = 'Empty transcript received';

    private const MAX_LENGTH = 200;

    /** Reason to store on the lecture for a throwable raised while processing it. */
    public static function forThrowable(Throwable $e): string
    {
        if ($e instanceof TimeoutExceededException) {
            return ProcessLectureJob::TIMEOUT_FAILURE_REASON;
        }

        $message = trim($e->getMessage());

        // AI pipeline exceptions are written to be user-facing, so they are kept
        // as long as they carry nothing a student should not see.
        if ($e instanceof AiRequestFailedException) {
            return self::clean($message) ?? self::GENERIC;
        }

        if ($message === self::EMPTY_TRANSCRIPT) {
            return $message;
        }

        // Anything else is only kept when it is a short, plain provider status line
        // such as "Gemini 500" or "Gemini transcription failed (HTTP 500)".
        if (preg_match('/^(Gemini|OpenAI|AI provider)\b[A-Za-z0-9 .:,()\-]{0,120}$/', $message) === 1) {
            return self::clean($message) ?? self::GENERIC;
        }

        return self::GENERIC;
    }

    /**
     * Failure text for display. Covers rows written before the job sanitised its
     * reasons: the original text is shown only when it is plainly safe.
     */
    public static function forDisplay(?string $reason): ?string
    {
        if ($reason === null || trim($reason) === '') {
            return null;
        }

        return self::clean(trim($reason)) ?? self::GENERIC;
    }

    /** The message itself when it is plain and short; null when it must not be shown. */
    private static function clean(string $message): ?string
    {
        if ($message === '' || mb_strlen($message) > self::MAX_LENGTH) {
            return null;
        }

        // Newlines, structured bodies, URLs, paths, credentials and long opaque tokens.
        if (preg_match('/[\r\n{}<>\[\]\\\\]|https?:|\bwww\.|[A-Za-z]:[\/\\\\]|\/[A-Za-z0-9_.-]+\/|bearer\s|api[_-]?key|secret|password|token|sk-|AIza|[A-Za-z0-9_-]{24,}/i', $message) === 1) {
            return null;
        }

        return $message;
    }
}
