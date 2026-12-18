<?php

namespace App\Integrations\Services;

use App\Integrations\DTOs\ErrorCategory;
use App\Integrations\DTOs\HealthStatus;
use App\Integrations\DTOs\TestResult;
use App\Integrations\Registry\IntegrationRegistry;
use App\Models\IntegrationHealth;
use App\Models\IntegrationTestResult;
use App\Models\User;

/**
 * Stores and interprets health. A stored result is bound to the configuration version it tested and ages:
 * the status shown is derived from the stored result AND the current state, so "connected" is never shown
 * for a configuration that changed since, an old result, or a disabled integration.
 */
class IntegrationHealthService
{
    public function __construct(
        private readonly IntegrationRegistry $registry,
        private readonly IntegrationSettingsService $settings,
        private readonly IntegrationErrors $errors,
    ) {
    }

    /** @param array<int, array{type: string, message: string}> $requiredActions */
    public function record(string $key, TestResult $result, ?int $configVersion, ?int $versionId, string $trigger, ?User $by, bool $updateHealth, array $requiredActions = []): IntegrationHealth
    {
        $env = $this->settings->environment();
        IntegrationTestResult::create([
            'integration_key' => $key, 'environment' => $env, 'version_id' => $versionId, 'config_version' => $configVersion,
            'status' => $result->status, 'latency_ms' => $result->latencyMs, 'checks' => $result->checks,
            'trigger' => $trigger, 'requested_by' => $by?->id, 'created_at' => now(),
        ]);

        $health = IntegrationHealth::firstOrNew(['integration_key' => $key, 'environment' => $env]);
        if (! $updateHealth) {
            return $health; // a candidate test must not change what the live integration reports
        }

        $failure = HealthStatus::isFailure($result->status) || $result->status === HealthStatus::RESTART_REQUIRED;
        $status = $result->status;
        if ($result->isSuccess() && $requiredActions) {
            // the credentials work, but a restart/rebuild is still pending until a later test proves it
            $status = HealthStatus::RESTART_REQUIRED;
        }

        $health->fill([
            'status' => $status,
            'config_version' => $configVersion,
            'last_tested_at' => now(),
            'latency_ms' => $result->latencyMs,
            'checks' => $result->checks,
            'consecutive_failures' => $failure ? ($health->consecutive_failures ?? 0) + 1 : 0,
            'last_error_category' => $result->errorCategory,
            'last_error_message' => $failure ? mb_substr((string) $result->message, 0, 480) : null,
        ]);
        if ($result->isSuccess()) {
            $health->last_success_at = now();
        }
        if ($failure) {
            $health->last_failure_at = now();
            $this->errors->record($key, 'connection_test', $result->errorCategory ?? ErrorCategory::UNKNOWN_ERROR, (string) $result->message, $configVersion);
        }
        $health->save();

        return $health;
    }

    /** Marks that something outside the application still has to happen before the saved change is real. */
    public function markRestartRequired(string $key, ?int $configVersion): void
    {
        IntegrationHealth::updateOrCreate(
            ['integration_key' => $key, 'environment' => $this->settings->environment()],
            ['status' => HealthStatus::RESTART_REQUIRED, 'config_version' => $configVersion],
        );
    }

    /** Health after a configuration change that has not been tested yet. */
    public function markUntested(string $key, ?int $configVersion): void
    {
        IntegrationHealth::updateOrCreate(
            ['integration_key' => $key, 'environment' => $this->settings->environment()],
            ['status' => HealthStatus::NOT_TESTED, 'config_version' => $configVersion, 'consecutive_failures' => 0],
        );
    }

    /**
     * The status the UI shows, with how it was derived.
     *
     * @return array<string, mixed>
     */
    public function summary(string $key): array
    {
        $provider = $this->registry->get($key);
        $meta = $provider->meta();
        $effective = $this->settings->effective($key);
        $health = IntegrationHealth::where('integration_key', $key)->where('environment', $this->settings->environment())->first();

        $configured = $provider->isConfigured($effective['values']);
        $status = HealthStatus::NOT_TESTED;
        $reason = 'Configured, not tested yet.';
        $stale = false;

        if (($meta['status'] ?? 'supported') === 'disabled') {
            $status = HealthStatus::DISABLED;
            $reason = 'Disabled and out of scope.';
        } elseif (($meta['status'] ?? '') === 'unsupported') {
            $status = HealthStatus::UNSUPPORTED;
            $reason = 'Not supported by the code yet.';
        } elseif ($effective['state'] === 'decrypt_failed') {
            $status = HealthStatus::INVALID_CREDENTIALS;
            $reason = 'A stored credential cannot be decrypted with the configured encryption keys.';
        } elseif (! $effective['enabled'] && ($meta['supports_enable'] ?? false)) {
            $status = HealthStatus::DISABLED;
            $reason = 'Disabled by an administrator.';
        } elseif (! $configured) {
            $status = HealthStatus::NOT_CONFIGURED;
            $reason = 'Required settings are missing.';
        } elseif ($health && $health->status !== HealthStatus::NOT_TESTED) {
            $status = $health->status;
            $reason = $health->last_error_message ?: 'Last test: '.$health->status.'.';
            if ($health->config_version !== null && $effective['version'] !== null && (int) $health->config_version !== (int) $effective['version']) {
                $status = HealthStatus::NOT_TESTED;
                $reason = 'The configuration changed after the last test.';
            } elseif ($health->last_tested_at && $health->last_tested_at->lt(now()->subMinutes((int) config('integrations.health_stale_minutes', 1440)))) {
                $stale = true;
            }
        }

        return [
            'status' => $status,
            'reason' => $reason,
            'stale' => $stale,
            'configured' => $configured,
            'enabled' => $effective['enabled'],
            'last_tested_at' => $health?->last_tested_at?->toIso8601String(),
            'last_success_at' => $health?->last_success_at?->toIso8601String(),
            'last_failure_at' => $health?->last_failure_at?->toIso8601String(),
            'latency_ms' => $health?->latency_ms,
            'consecutive_failures' => (int) ($health->consecutive_failures ?? 0),
            'last_error_category' => $health?->last_error_category,
            'tested_version' => $health?->config_version,
            'checks' => $health?->checks ?? [],
        ];
    }

    /**
     * Registry-driven overview for the Admin dashboard.
     *
     * @return array<string, mixed>
     */
    public function overview(): array
    {
        $items = [];
        $critical = [];
        $optional = [];
        $pending = 0;
        $activeAi = (string) ($this->settings->effective('ai_settings')['values']['active_provider'] ?? 'gemini');
        foreach ($this->registry->all() as $key => $provider) {
            $meta = $provider->meta();
            $summary = $this->summary($key);
            // Only the ACTIVE AI provider is critical: an unconfigured OpenAI is not a failure while Gemini works.
            $criticality = in_array($key, ['gemini', 'openai'], true)
                ? ($key === $activeAi ? 'critical' : 'optional')
                : ($meta['criticality'] ?? 'optional');
            $item = [
                'key' => $key,
                'name' => $meta['name'],
                'category' => $meta['category'],
                'criticality' => $criticality,
                'status' => $summary['status'],
                'stale' => $summary['stale'],
                'enabled' => $summary['enabled'],
                'link' => '/admin/integrations?tab='.$key,
            ];
            $items[] = $item;
            $failing = HealthStatus::isFailure($summary['status']) || $summary['status'] === HealthStatus::RESTART_REQUIRED;
            // A critical integration that is not configured is a failure; an optional one that is simply
            // not configured or disabled is not.
            if ($item['criticality'] === 'critical' && $summary['status'] === HealthStatus::NOT_CONFIGURED) {
                $failing = true;
            }
            if ($failing && ($item['criticality'] === 'critical')) {
                $critical[] = $key;
            } elseif ($failing) {
                $optional[] = $key;
            }
        }

        $pending = \App\Models\IntegrationConfig::where('environment', $this->settings->environment())->whereNotNull('pending_version_id')->count();

        $aiOk = $this->settings->isConfigured($activeAi);

        return [
            'items' => $items,
            'critical_failures' => $critical,
            'optional_failures' => $optional,
            'pending_changes' => $pending,
            'active_ai_provider' => $activeAi,
            'ai_ready' => $aiOk,
            'generated_at' => now()->toIso8601String(),
        ];
    }
}
