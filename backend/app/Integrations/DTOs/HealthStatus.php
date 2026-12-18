<?php

namespace App\Integrations\DTOs;

final class HealthStatus
{
    public const NOT_CONFIGURED = 'not_configured';
    public const NOT_TESTED = 'not_tested';
    public const CONNECTED = 'connected';
    public const DEGRADED = 'degraded';
    public const INVALID_CREDENTIALS = 'invalid_credentials';
    public const PERMISSION_DENIED = 'permission_denied';
    public const RATE_LIMITED = 'rate_limited';
    public const QUOTA_EXCEEDED = 'quota_exceeded';
    public const PROVIDER_UNAVAILABLE = 'provider_unavailable';
    public const TIMEOUT = 'timeout';
    public const NETWORK_ERROR = 'network_error';
    public const DISABLED = 'disabled';
    public const RESTART_REQUIRED = 'restart_required';
    public const REAUTHORIZATION_REQUIRED = 'reauthorization_required';
    public const STALE = 'stale';
    public const EXTERNAL_SETUP_REQUIRED = 'external_setup_required';
    public const UNSUPPORTED = 'unsupported';

    /** @return array<int, string> */
    public static function all(): array
    {
        return array_values((new \ReflectionClass(self::class))->getConstants());
    }

    /** Statuses that mean something is wrong and a person should look. */
    public static function isFailure(string $status): bool
    {
        return in_array($status, [
            self::INVALID_CREDENTIALS, self::PERMISSION_DENIED, self::RATE_LIMITED, self::QUOTA_EXCEEDED,
            self::PROVIDER_UNAVAILABLE, self::TIMEOUT, self::NETWORK_ERROR, self::REAUTHORIZATION_REQUIRED, self::DEGRADED,
        ], true);
    }
}
