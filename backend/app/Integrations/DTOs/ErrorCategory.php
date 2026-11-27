<?php

namespace App\Integrations\DTOs;

final class ErrorCategory
{
    public const AUTHENTICATION_FAILED = 'AUTHENTICATION_FAILED';
    public const PERMISSION_DENIED = 'PERMISSION_DENIED';
    public const RATE_LIMITED = 'RATE_LIMITED';
    public const QUOTA_EXCEEDED = 'QUOTA_EXCEEDED';
    public const INVALID_CONFIGURATION = 'INVALID_CONFIGURATION';
    public const MODEL_UNAVAILABLE = 'MODEL_UNAVAILABLE';
    public const PROVIDER_UNAVAILABLE = 'PROVIDER_UNAVAILABLE';
    public const NETWORK_ERROR = 'NETWORK_ERROR';
    public const TIMEOUT = 'TIMEOUT';
    public const WEBHOOK_FAILED = 'WEBHOOK_FAILED';
    public const UNKNOWN_ERROR = 'UNKNOWN_ERROR';

    /** Suggested next step shown to the admin next to a recorded error. */
    public const RESOLUTION = [
        self::AUTHENTICATION_FAILED => 'Replace the credential with a valid one, test it, then activate it.',
        self::PERMISSION_DENIED => 'Grant the account the permissions the integration needs in the provider console.',
        self::RATE_LIMITED => 'Wait and retry; reduce how often the integration is used.',
        self::QUOTA_EXCEEDED => 'Raise the provider quota or wait for it to reset.',
        self::INVALID_CONFIGURATION => 'Fill in the missing or invalid fields.',
        self::MODEL_UNAVAILABLE => 'Choose a model the provider currently offers.',
        self::PROVIDER_UNAVAILABLE => 'The provider is down or overloaded; retry later.',
        self::NETWORK_ERROR => 'Check connectivity from the server to the provider.',
        self::TIMEOUT => 'Retry; consider raising the timeout if it keeps happening.',
        self::WEBHOOK_FAILED => 'Check the webhook secret and that the provider can reach the webhook URL.',
        self::UNKNOWN_ERROR => 'See the reference ID when contacting support.',
    ];

    /** Map an error category onto the health status shown in the UI. */
    public static function toHealthStatus(string $category): string
    {
        return match ($category) {
            self::AUTHENTICATION_FAILED => HealthStatus::INVALID_CREDENTIALS,
            self::PERMISSION_DENIED => HealthStatus::PERMISSION_DENIED,
            self::RATE_LIMITED => HealthStatus::RATE_LIMITED,
            self::QUOTA_EXCEEDED => HealthStatus::QUOTA_EXCEEDED,
            self::PROVIDER_UNAVAILABLE, self::MODEL_UNAVAILABLE => HealthStatus::PROVIDER_UNAVAILABLE,
            self::TIMEOUT => HealthStatus::TIMEOUT,
            self::NETWORK_ERROR => HealthStatus::NETWORK_ERROR,
            self::INVALID_CONFIGURATION => HealthStatus::NOT_CONFIGURED,
            default => HealthStatus::DEGRADED,
        };
    }

    /** Classify an HTTP status code from a provider. */
    public static function fromHttp(int $status): string
    {
        return match (true) {
            $status === 401 => self::AUTHENTICATION_FAILED,
            $status === 403 => self::PERMISSION_DENIED,
            $status === 404 => self::MODEL_UNAVAILABLE,
            $status === 408 => self::TIMEOUT,
            $status === 429 => self::RATE_LIMITED,
            $status >= 500 => self::PROVIDER_UNAVAILABLE,
            $status >= 400 => self::INVALID_CONFIGURATION,
            default => self::UNKNOWN_ERROR,
        };
    }
}
