<?php

namespace App\Services\Zoom;

/** A Zoom call failed. The message and reason are already free of secrets and tokens. */
class ZoomApiException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status = 0, public readonly string $reason = '', public readonly int $retryAfter = 0)
    {
        parent::__construct($message, $status);
    }

    public function isRateLimited(): bool
    {
        return $this->status === 429;
    }

    public function isAuthentication(): bool
    {
        return in_array($this->status, [400, 401], true) && $this->reason !== '' && str_contains(strtolower($this->reason), 'invalid');
    }
}
