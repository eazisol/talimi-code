<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * The CRM email endpoint did not accept a message. Only thrown when a caller
 * opts in (the queued SendNotificationEmailJob) so the job can be retried;
 * synchronous request paths never see it.
 *
 * The message carries the HTTP status at most. It never holds the provider
 * response body, the recipients or the API key.
 */
class EmailDeliveryException extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $status = null, public readonly bool $retryable = true, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    /** Throttling, request timeouts and 5xx are worth another attempt; other 4xx will not change. */
    public static function forStatus(int $status): self
    {
        return new self(
            "Email API responded with HTTP {$status}",
            $status,
            $status === 408 || $status === 425 || $status === 429 || $status >= 500,
        );
    }

    public static function forConnectionFailure(Throwable $previous): self
    {
        return new self('Email API request failed before a response was received', null, true, $previous);
    }
}
