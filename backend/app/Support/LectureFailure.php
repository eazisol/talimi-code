<?php

namespace App\Support;

use App\Exceptions\AiQuotaExhaustedException;
use App\Jobs\ProcessLectureJob;
use App\Models\Lecture;

/**
 * Maps the free-text `lectures.failure_reason` (English, written by the pipeline and often
 * carrying a provider detail) onto a small set of stable codes the frontend can translate.
 * The raw text stays in the database and logs; only the additive `failure_code` is new.
 */
class LectureFailure
{
    public const TIMEOUT = 'timeout';

    public const PROVIDER_BLOCKED = 'provider_blocked';

    public const PROVIDER_UNAVAILABLE = 'provider_unavailable';

    public const INVALID_FILE = 'invalid_file';

    public const QUOTA = 'quota';

    /** Daily provider quota used up: retry manually later (never auto-retried). */
    public const QUOTA_EXHAUSTED = 'quota_exhausted';

    /** Provider timed out or was unreachable for the whole bounded retry window. */
    public const PROVIDER_UNREACHABLE = 'provider_unreachable';

    public const UNKNOWN = 'processing_failed';

    public const CODES = [
        self::TIMEOUT, self::PROVIDER_BLOCKED, self::PROVIDER_UNAVAILABLE,
        self::INVALID_FILE, self::QUOTA, self::QUOTA_EXHAUSTED, self::PROVIDER_UNREACHABLE, self::UNKNOWN,
    ];

    public static function code(?string $reason): ?string
    {
        if ($reason === null || trim($reason) === '') {
            return null;
        }

        $r = strtolower($reason);

        return match (true) {
            $reason === AiQuotaExhaustedException::USER_MESSAGE => self::QUOTA_EXHAUSTED,

            $reason === ProcessLectureJob::PROVIDER_UNREACHABLE_REASON => self::PROVIDER_UNREACHABLE,

            $reason === ProcessLectureJob::PROVIDER_STILL_DOWN_REASON => self::PROVIDER_UNAVAILABLE,

            $reason === ProcessLectureJob::TIMEOUT_FAILURE_REASON,
            str_contains($r, 'took too long'),
            str_contains($r, 'timed out') => self::TIMEOUT,

            str_contains($r, 'quota'),
            str_contains($r, 'rate limit'),
            str_contains($r, 'rate-limited'),
            str_contains($r, 'too many requests'),
            (bool) preg_match('/\(http 429\)/', $r) => self::QUOTA,

            str_contains($r, 'transcription accepts files up to'),
            str_contains($r, 'could not be opened'),
            str_contains($r, 'transcription failed (http 400)'),
            str_contains($r, 'empty transcript') => self::INVALID_FILE,

            str_contains($r, 'returned an empty'),
            str_contains($r, 'returned empty text'),
            str_contains($r, 'could not transcribe this audio'),
            str_contains($r, 'blocked'),
            str_contains($r, 'safety'),
            str_contains($r, 'returned no usable'),
            str_contains($r, 'unparseable') => self::PROVIDER_BLOCKED,

            $reason === Lecture::RETRYING_AFTER_PROVIDER_OUTAGE,
            str_contains($r, 'high demand'),
            str_contains($r, 'unavailable'),
            str_contains($r, 'no longer available'),
            str_contains($r, 'not configured'),
            (bool) preg_match('/\(http (5\d\d|404)\)/', $r),
            str_contains($r, 'before a model could run') => self::PROVIDER_UNAVAILABLE,

            default => self::UNKNOWN,
        };
    }
}
