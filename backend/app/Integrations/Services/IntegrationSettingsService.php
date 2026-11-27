<?php

namespace App\Integrations\Services;

use App\Integrations\Contracts\IntegrationProvider;
use App\Integrations\Exceptions\IntegrationException;
use App\Integrations\Registry\IntegrationRegistry;
use App\Integrations\Security\SecretCipher;
use App\Models\IntegrationConfig;
use App\Models\IntegrationVersion;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * THE credential resolver. Business code keeps reading config('services.*') etc.; this service is what puts
 * the effective values there, so there is exactly one place that decides what an integration uses:
 *
 *  1. No database record for the integration  -> the server environment (unchanged behaviour; nothing applied).
 *  2. A database-managed integration          -> the ACTIVE version's values override the environment.
 *       - explicitly disabled                 -> credentials are cleared, the environment is NOT used as a fallback.
 *       - a secret that was removed on purpose-> stays empty, the environment is NOT used again.
 *       - a secret that cannot be decrypted   -> the integration is switched off (fail secure) and logged.
 *  3. Other settings absent from a version    -> the server environment value.
 *
 * It runs at boot, at the start of every queued job and in the worker loop (so a long-running worker never
 * keeps a stale credential), compares a cheap revision counter, and keeps decrypted secrets only in this
 * process's memory: never in a shared cache, never in a job payload.
 */
class IntegrationSettingsService
{
    /** @var array<string, array<string, mixed>>|null integration => field => value read from config before any overlay */
    private ?array $baseline = null;

    private ?int $appliedRevision = null;

    /** @var \Illuminate\Support\Collection<string, IntegrationConfig>|null one query for all configs of this environment */
    private ?\Illuminate\Support\Collection $configRows = null;

    /** @var array<string, array<string, mixed>> */
    private array $effectiveMemo = [];

    public function __construct(private readonly IntegrationRegistry $registry, private readonly SecretCipher $cipher)
    {
    }

    public function environment(): string
    {
        return (string) config('integrations.environment', 'production');
    }

    // ---------------------------------------------------------------- revision / refresh

    public function revision(): int
    {
        try {
            return (int) Cache::get('integrations:revision', 0);
        } catch (Throwable) {
            return 0;
        }
    }

    /** Called after every activation, rollback or enable/disable so every process re-reads. */
    public function bumpRevision(): void
    {
        $this->configRows = null;
        $this->effectiveMemo = [];
        try {
            Cache::forever('integrations:revision', $this->revision() + 1);
        } catch (Throwable) {
            // cache unavailable: processes pick the change up at their next boot
        }
    }

    /** Apply database-managed settings to the Laravel config (idempotent, cheap when nothing changed). */
    public function refresh(bool $force = false): void
    {
        if (! $this->tablesExist()) {
            return;
        }
        $this->snapshotBaseline();

        $revision = $this->revision();
        if (! $force && $this->appliedRevision === $revision) {
            return;
        }
        $this->effectiveMemo = [];

        foreach ($this->registry->all() as $key => $provider) {
            if ($this->configFor($key) === null) {
                continue; // not database-managed: leave the server configuration exactly as it is
            }
            $effective = $this->effective($key);
            if ($effective['source'] === 'environment') {
                continue;
            }
            $provider->apply($effective['values'], $effective['enabled']);
        }
        $this->appliedRevision = $revision;
    }

    // ---------------------------------------------------------------- reading

    /**
     * @return array{source: string, enabled: bool, values: array<string, mixed>, version: ?int, version_id: ?int, state: string, secrets_present: array<string, bool>}
     */
    public function effective(string $key): array
    {
        if (isset($this->effectiveMemo[$key])) {
            return $this->effectiveMemo[$key];
        }
        $provider = $this->registry->get($key);
        $this->snapshotBaseline();
        $baseline = $this->baseline[$key] ?? [];

        $config = $this->configFor($key);
        $version = $config?->active_version_id ? IntegrationVersion::find($config->active_version_id) : null;

        if ($config === null || ($version === null && $config->enabled === null)) {
            return $this->effectiveMemo[$key] = [
                'source' => 'environment',
                'enabled' => $provider->envEnabled($baseline),
                'values' => $baseline,
                'version' => null,
                'version_id' => null,
                'state' => 'ok',
                'secrets_present' => $this->presence($provider, $baseline),
            ];
        }

        $values = $baseline;
        $state = 'ok';
        $present = [];
        if ($version !== null) {
            $settings = (array) $version->settings;
            $cleared = (array) $version->cleared_fields;
            $secrets = $version->secrets_encrypted ? json_decode($version->secrets_encrypted, true) : [];
            foreach ($provider->fields() as $field) {
                if ($field->configPath === null && $field->type === 'readonly') {
                    continue;
                }
                if ($field->isSensitive()) {
                    $values[$field->name] = '';
                    if (isset($secrets[$field->name])) {
                        try {
                            $values[$field->name] = $this->cipher->decrypt($secrets[$field->name], $this->context($key, $field->name, (int) $version->version));
                        } catch (IntegrationException $e) {
                            $state = 'decrypt_failed';
                            Log::error('Integration secret could not be decrypted', ['integration' => $key, 'field' => $field->name, 'version' => $version->version]);
                        }
                    }
                    // a removed secret stays removed; a secret never set falls back to nothing, not to the environment
                    $present[$field->name] = $values[$field->name] !== '';
                } elseif (array_key_exists($field->name, $settings)) {
                    $values[$field->name] = $settings[$field->name];
                }
            }
        }

        $enabled = $config->enabled ?? $provider->envEnabled($values);
        if ($state === 'decrypt_failed') {
            $enabled = false; // fail secure
        }

        return $this->effectiveMemo[$key] = [
            'source' => $config->source === 'imported' ? 'imported' : 'database',
            'enabled' => (bool) $enabled,
            'values' => $values,
            'version' => $version?->version,
            'version_id' => $version?->id,
            'state' => $state,
            'secrets_present' => $present,
        ];
    }

    public function isConfigured(string $key): bool
    {
        $effective = $this->effective($key);

        return $effective['enabled'] && $this->registry->get($key)->isConfigured($effective['values']);
    }

    /** The server-environment value of one field, read before any overlay. */
    public function baseline(string $key, string $field): mixed
    {
        $this->snapshotBaseline();

        return $this->baseline[$key][$field] ?? null;
    }

    /** @return array<string, mixed> */
    public function baselineValues(string $key): array
    {
        $this->snapshotBaseline();

        return $this->baseline[$key] ?? [];
    }

    public function context(string $key, string $field, int $version): string
    {
        return $this->environment().':'.$key.':'.$field.':'.$version;
    }

    public function flush(): void
    {
        $this->configRows = null;
        $this->effectiveMemo = [];
        $this->appliedRevision = null;
    }

    // ---------------------------------------------------------------- internals

    private function configFor(string $key): ?IntegrationConfig
    {
        if (! $this->tablesExist()) {
            return null;
        }
        $this->configRows ??= IntegrationConfig::where('environment', $this->environment())->get()->keyBy('integration_key');

        return $this->configRows->get($key);
    }

    private function snapshotBaseline(): void
    {
        if ($this->baseline !== null) {
            return;
        }
        $this->baseline = [];
        foreach ($this->registry->all() as $key => $provider) {
            foreach ($provider->fields() as $field) {
                if ($field->configPath === null) {
                    continue;
                }
                $value = config($field->configPath);
                $this->baseline[$key][$field->name] = $value;
            }
        }
    }

    /** @param array<string, mixed> $values */
    private function presence(IntegrationProvider $provider, array $values): array
    {
        $present = [];
        foreach ($provider->fields() as $field) {
            if ($field->isSensitive()) {
                $present[$field->name] = filled($values[$field->name] ?? null);
            }
        }

        return $present;
    }

    private bool $tablesChecked = false;

    private function tablesExist(): bool
    {
        // Only a positive answer is remembered: during migrations (and in tests that migrate after boot)
        // the tables appear later in the same process.
        if ($this->tablesChecked) {
            return true;
        }
        try {
            $this->tablesChecked = Schema::hasTable('integration_configs');
        } catch (Throwable) {
            return false;
        }

        return $this->tablesChecked;
    }
}
