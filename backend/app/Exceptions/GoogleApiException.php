<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * A Google API call that could not be completed, classified so callers can pick
 * an honest HTTP status.
 *
 * Nothing here ever maps to 502: that status belongs to the gateway in front of
 * this app, and returning it ourselves makes an upstream problem look like the
 * API is down.
 */
class GoogleApiException extends RuntimeException
{
    /** Google was never connected, or the feature's scope was never granted. */
    public const NOT_CONNECTED = 'not_connected';

    /** The grant is gone (revoked in the Google account, or expired). */
    public const REAUTH_REQUIRED = 'reauth_required';

    /** Google is throttling us; the same call may succeed later. */
    public const RATE_LIMITED = 'rate_limited';

    /** Google is unreachable or erroring — retryable, not the caller's fault. */
    public const UNAVAILABLE = 'unavailable';

    /** Google rejected the call for a reason we do not handle specifically. */
    public const FAILED = 'failed';

    private function __construct(
        public readonly string $reason,
        string $message,
        public readonly ?int $retryAfter = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function notConnected(): self
    {
        return new self(self::NOT_CONNECTED, 'Google Calendar is not connected.');
    }

    public static function reconnectRequired(string $detail = ''): self
    {
        return new self(
            self::REAUTH_REQUIRED,
            'Talimi no longer has access to your Google account. Please reconnect it.'.($detail ? ' ('.$detail.')' : ''),
        );
    }

    public static function rateLimited(?int $retryAfter = null): self
    {
        return new self(
            self::RATE_LIMITED,
            'Google is rate limiting Talimi right now. Please try again in a moment.',
            $retryAfter,
        );
    }

    public static function unavailable(?Throwable $previous = null): self
    {
        return new self(
            self::UNAVAILABLE,
            'Talimi could not reach Google. Please try again in a moment.',
            null,
            $previous,
        );
    }

    public static function failed(string $detail): self
    {
        return new self(self::FAILED, 'Google rejected the request: '.$detail);
    }

    /** The HTTP status this failure should surface as. */
    public function status(): int
    {
        return match ($this->reason) {
            self::NOT_CONNECTED, self::REAUTH_REQUIRED => 409,
            self::RATE_LIMITED => 429,
            self::UNAVAILABLE => 503,
            default => 500,
        };
    }

    /** Machine-readable code for the client, namespaced per feature. */
    public function code(string $feature = 'GOOGLE'): string
    {
        return $feature.'_'.strtoupper($this->reason);
    }

    /** Expected outcomes are not worth an alert; genuine failures are. */
    public function shouldReport(): bool
    {
        return in_array($this->reason, [self::UNAVAILABLE, self::FAILED], true);
    }
}
