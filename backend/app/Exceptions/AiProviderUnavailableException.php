<?php

namespace App\Exceptions;

/**
 * The provider answered 500/502/503/504 (an outage, not a rate limit). It EXTENDS
 * AiRateLimitedException on purpose: the lecture job, the GET rescue and
 * Lecture::failedBecauseRetryableProviderOutage keep treating it as retryable. Only the
 * interactive controllers tell it apart (see App\Support\AiErrorResponder) so a provider
 * outage is never shown to the student as "rate limited".
 */
class AiProviderUnavailableException extends AiRateLimitedException {}
