<?php

namespace App\Services\Zoom;

/** A summary cannot be produced for a stable, user-safe reason (no transcript, not authorized, transcript unreadable). */
class ZoomSummaryException extends \RuntimeException
{
    public function __construct(string $message, public readonly string $reason)
    {
        parent::__construct($message);
    }
}
