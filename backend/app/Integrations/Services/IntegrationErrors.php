<?php

namespace App\Integrations\Services;

use App\Integrations\DTOs\ErrorCategory;
use App\Integrations\Security\Redactor;
use App\Models\IntegrationError;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sanitized, aggregated integration errors. One row per (integration, operation, category, config version)
 * with an occurrence counter, so a provider outage cannot grow the table without bound. The raw provider
 * payload is never stored: only a redacted, truncated description.
 */
class IntegrationErrors
{
    public function record(string $integration, string $operation, string $category, string $message, ?int $configVersion = null): IntegrationError
    {
        $env = (string) config('integrations.environment');
        $clean = Redactor::clean($message, [], 300);

        $row = IntegrationError::where('integration_key', $integration)->where('environment', $env)
            ->where('operation', $operation)->where('category', $category)
            ->where('config_version', $configVersion)->first();

        if ($row) {
            $row->update(['occurrences' => $row->occurrences + 1, 'last_seen_at' => now(), 'message' => $clean]);

            return $row;
        }

        return IntegrationError::create([
            'integration_key' => $integration, 'environment' => $env, 'operation' => mb_substr($operation, 0, 64),
            'category' => $category, 'message' => $clean, 'config_version' => $configVersion, 'occurrences' => 1,
            'reference' => 'ERR-'.strtoupper(Str::random(8)), 'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);
    }

    /** Best-effort classification of an exception thrown by provider code. */
    public function recordThrowable(string $integration, string $operation, Throwable $e): IntegrationError
    {
        $message = strtolower($e->getMessage());
        $category = match (true) {
            str_contains($message, '401') || str_contains($message, 'api key') || str_contains($message, 'unauthor') => ErrorCategory::AUTHENTICATION_FAILED,
            str_contains($message, '403') || str_contains($message, 'permission') => ErrorCategory::PERMISSION_DENIED,
            str_contains($message, '429') || str_contains($message, 'rate') => ErrorCategory::RATE_LIMITED,
            str_contains($message, 'quota') || str_contains($message, 'exhausted') => ErrorCategory::QUOTA_EXCEEDED,
            str_contains($message, 'timed out') || str_contains($message, 'timeout') => ErrorCategory::TIMEOUT,
            str_contains($message, 'not found') || str_contains($message, 'model') => ErrorCategory::MODEL_UNAVAILABLE,
            str_contains($message, 'could not resolve') || str_contains($message, 'connection') => ErrorCategory::NETWORK_ERROR,
            str_contains($message, '5') && str_contains($message, 'unavailable') => ErrorCategory::PROVIDER_UNAVAILABLE,
            default => ErrorCategory::UNKNOWN_ERROR,
        };

        return $this->record($integration, $operation, $category, $e->getMessage());
    }

    /** Deletes errors older than the retention period (called by the retention command). */
    public function prune(): int
    {
        return IntegrationError::where('last_seen_at', '<', now()->subDays((int) config('integrations.retention.error_days', 90)))->delete();
    }
}
