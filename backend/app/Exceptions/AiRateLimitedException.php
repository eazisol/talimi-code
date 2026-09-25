<?php

namespace App\Exceptions;

/**
 * Raised when the AI provider rejects a call for quota, rate, or temporary
 * capacity reasons so callers can treat it as retryable.
 */
class AiRateLimitedException extends AiRequestFailedException {}
