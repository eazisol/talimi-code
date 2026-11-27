<?php

namespace App\Integrations\Exceptions;

use RuntimeException;

/** Base class. Messages are written to be safe to show an admin: they never contain a secret. */
class IntegrationException extends RuntimeException
{
    public function __construct(string $message, public readonly string $reason = 'integration_error', public readonly int $status = 422)
    {
        parent::__construct($message);
    }

    /** Rendered as a safe JSON error wherever it escapes a controller (for example an unknown integration key). */
    public function render($request)
    {
        return response()->json(['message' => $this->getMessage(), 'code' => strtoupper($this->reason)], $this->status)
            ->header('Cache-Control', 'no-store, private');
    }

    /** These are expected, user-facing conditions: they are not reported as application errors. */
    public function report(): bool
    {
        return true;
    }
}
