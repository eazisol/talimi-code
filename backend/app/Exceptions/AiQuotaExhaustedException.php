<?php

namespace App\Exceptions;

/**
 * The provider reported a per-day quota as used up (Google: RESOURCE_EXHAUSTED with a
 * "PerDay" quota). Waiting five minutes cannot fix that, so unlike AiRateLimitedException
 * it is NOT retried automatically: the lecture fails with a stable, safe reason and the
 * student retries manually later. The message never carries provider text.
 */
class AiQuotaExhaustedException extends AiRequestFailedException
{
    public const CODE = 'AI_QUOTA_EXHAUSTED';

    public const USER_MESSAGE = 'AI daily quota reached. Please retry later.';

    public static function make(): self
    {
        return new self(self::USER_MESSAGE);
    }
}
