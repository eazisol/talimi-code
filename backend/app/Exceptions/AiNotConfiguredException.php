<?php

namespace App\Exceptions;

/**
 * Raised before any HTTP call when the active AI provider has no API key.
 *
 * It is deliberately NOT an AiRateLimitedException: a missing key will not fix
 * itself on retry, so the lecture pipeline fails fast and controllers answer
 * 503 AI_NOT_CONFIGURED. The message is safe to show to students (it is stored
 * as the lecture failure_reason) and never names the env var or any secret.
 */
class AiNotConfiguredException extends AiRequestFailedException
{
    public const CODE = 'AI_NOT_CONFIGURED';

    public const USER_MESSAGE = 'AI provider not configured. Please contact support.';

    public static function make(): self
    {
        return new self(self::USER_MESSAGE);
    }
}
