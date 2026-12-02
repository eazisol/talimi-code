<?php

namespace App\Integrations\Services;

use App\Integrations\DTOs\HealthStatus;

/**
 * Maps the raw health summary onto the nine statuses an administrator reasons about, with the exact next action.
 * "Operational" requires a PASSING end-to-end check: a successful authentication or a 200 answer never gets there.
 */
final class IntegrationStatusResolver
{
    public const NOT_CONFIGURED = 'not_configured';
    public const MISSING_CREDENTIALS = 'missing_credentials';
    public const EXTERNAL_SETUP_REQUIRED = 'external_setup_required';
    public const PENDING_CONFIGURATION = 'pending_configuration';
    public const CONNECTION_VERIFIED = 'connection_verified';
    public const E2E_PENDING = 'end_to_end_pending';
    public const OPERATIONAL = 'operational';
    public const FAILED = 'failed';
    public const DISABLED = 'disabled';

    /**
     * @param  array<string, mixed>  $health  IntegrationHealthService::summary()
     * @param  array<int, string>  $missing  labels of required fields with no value
     * @param  bool  $hasAnyValue  at least one credential/setting is stored
     * @param  int|null  $pendingVersion  a saved-but-not-active version, if any
     * @return array{state: string, next_action: string, detail: string}
     */
    public function resolve(array $health, array $missing, bool $hasAnyValue, ?int $pendingVersion, bool $isDisabledByScope = false): array
    {
        $status = (string) ($health['status'] ?? HealthStatus::NOT_TESTED);

        if ($isDisabledByScope || $status === HealthStatus::UNSUPPORTED) {
            return $this->out(self::DISABLED, 'Nothing to do: this integration is out of the approved scope.', (string) ($health['reason'] ?? 'Out of scope.'));
        }
        if ($status === HealthStatus::DISABLED) {
            return $this->out(self::DISABLED, 'Turn this integration on to configure and test it.', (string) ($health['reason'] ?? 'Disabled by an administrator.'));
        }
        if ($missing !== []) {
            return $hasAnyValue
                ? $this->out(self::MISSING_CREDENTIALS, 'Enter: '.implode(', ', $missing).'.', 'Required settings are missing.')
                : $this->out(self::NOT_CONFIGURED, 'Enter the required settings ('.implode(', ', $missing).').', 'Nothing is configured yet.');
        }
        if ($pendingVersion !== null) {
            return $this->out(self::PENDING_CONFIGURATION, 'Test the saved changes, then Activate.', 'Saved version '.$pendingVersion.' is waiting to be tested and activated.');
        }
        if (HealthStatus::isFailure($status) || $status === HealthStatus::REAUTHORIZATION_REQUIRED) {
            return $this->out(self::FAILED, (string) ($health['reason'] ?? 'Open Activity & history and fix the reported problem.'), 'The last connection test failed ('.$status.').');
        }
        if ($status === HealthStatus::EXTERNAL_SETUP_REQUIRED || $status === HealthStatus::RESTART_REQUIRED) {
            return $this->out(self::EXTERNAL_SETUP_REQUIRED, $status === HealthStatus::RESTART_REQUIRED ? 'Restart the server process, then test again.' : 'Complete the provider console steps below, then test again.', (string) ($health['reason'] ?? ''));
        }
        if ($status === HealthStatus::NOT_TESTED || ($health['last_tested_at'] ?? null) === null) {
            return $this->out(self::PENDING_CONFIGURATION, 'Run "Test connection".', 'Configured but not tested yet.');
        }
        if ($status === HealthStatus::CONNECTED) {
            $e2e = collect((array) ($health['checks'] ?? []))->firstWhere('name', 'end_to_end');
            if (($e2e['status'] ?? null) === 'ok') {
                return $this->out(self::OPERATIONAL, 'No action needed.', 'Connected and end-to-end verified.');
            }
            if ($e2e !== null) {
                return $this->out(self::E2E_PENDING, 'Run a real test to prove the full flow.', 'Login worked; end-to-end proof is still needed.');
            }

            return $this->out(self::CONNECTION_VERIFIED, 'Run a real test to prove the full flow.', 'Connection verified.');
        }

        return $this->out(self::PENDING_CONFIGURATION, 'Run "Test connection".', (string) ($health['reason'] ?? ''));
    }

    /** @return array{state: string, next_action: string, detail: string} */
    private function out(string $state, string $next, string $detail): array
    {
        return ['state' => $state, 'next_action' => $next, 'detail' => $detail];
    }
}
