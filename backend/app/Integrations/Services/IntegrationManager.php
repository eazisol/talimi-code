<?php

namespace App\Integrations\Services;

use App\Integrations\Contracts\IntegrationProvider;
use App\Integrations\DTOs\Field;
use App\Integrations\DTOs\HealthStatus;
use App\Integrations\DTOs\TestResult;
use App\Integrations\Exceptions\IntegrationException;
use App\Integrations\Registry\IntegrationRegistry;
use App\Integrations\Security\EndpointGuard;
use App\Integrations\Security\Redactor;
use App\Integrations\Security\SecretCipher;
use App\Integrations\Security\SecretMasker;
use App\Integrations\Services\IntegrationStatusResolver;
use App\Models\IntegrationAuditLog;
use App\Models\IntegrationConfig;
use App\Models\IntegrationHealth;
use App\Models\IntegrationVersion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The admin-facing workflow: pending configuration, candidate testing, atomic activation, enable/disable,
 * rollback and revocation. Every state change is a transaction with optimistic concurrency, is audited
 * (field names only) and bumps the revision so running processes pick it up.
 */
class IntegrationManager
{
    /** Test outcomes that mean "could not be proven either way", for which an explicit approval may stand in. */
    private const UNPROVEN = [null, 'not_tested', HealthStatus::UNSUPPORTED, HealthStatus::EXTERNAL_SETUP_REQUIRED, HealthStatus::RESTART_REQUIRED];

    public function __construct(
        private readonly IntegrationRegistry $registry,
        private readonly IntegrationSettingsService $settings,
        private readonly SecretCipher $cipher,
        private readonly IntegrationAudit $audit,
        private readonly IntegrationHealthService $health,
        private readonly EndpointGuard $guard,
    ) {
    }

    // =========================================================== describing

    /** @return array<string, mixed> everything the page needs about one integration; contains no secret */
    public function describe(string $key): array
    {
        $provider = $this->registry->get($key);
        $effective = $this->settings->effective($key);
        $config = $this->config($key);
        $active = $config?->active_version_id ? IntegrationVersion::find($config->active_version_id) : null;
        $pending = $config?->pending_version_id ? IntegrationVersion::find($config->pending_version_id) : null;
        $masks = (array) ($active?->secret_masks ?? []);

        $pendingValues = $this->pendingValuesOrNull($provider, $pending);
        $fieldStatus = $this->fieldStatuses($provider, $effective['values'], $effective['secrets_present'], $pendingValues);

        $fields = [];
        foreach ($provider->fields() as $field) {
            $row = $field->toPublicArray();
            $row['status'] = $fieldStatus[$field->name] ?? null;
            if ($field->isSensitive()) {
                $has = (bool) ($effective['secrets_present'][$field->name] ?? false);
                $row['has_value'] = $has;
                $row['masked'] = $has ? ($masks[$field->name] ?? SecretMasker::mask((string) ($effective['values'][$field->name] ?? ''))) : '';
                $row['value'] = null;
            } else {
                $row['value'] = $effective['values'][$field->name] ?? $field->default;
                if (in_array($field->name, ['redirect_uri', 'host', 'port', 'scheme', 'server_port', 'base_url', 'endpoint', 'api_url'], true) && $field->type === 'readonly') {
                    $row['value'] = $this->readonlyValue($key, $field);
                }
            }
            $fields[] = $row;
        }

        $dependencies = [];
        foreach ($provider->dependencies() as $dep) {
            if ($this->registry->has($dep)) {
                $dependencies[] = ['key' => $dep, 'name' => $this->registry->get($dep)->meta()['name'], 'status' => $this->health->summary($dep)['status']];
            }
        }

        $pendingBlock = null;
        if ($pending) {
            $pendingBlock = $this->versionView($pending);
            $pendingBlock['values'] = (array) $pending->settings;
            $pendingBlock['masked'] = (array) $pending->secret_masks;
            $pendingBlock['required_actions'] = $provider->requiredActions($this->changedBetween($provider, $active, $pending));
        }

        return [
            'key' => $key,
            'meta' => $this->publicMeta($provider),
            'fields' => $fields,
            'health' => $this->health->summary($key),
            'config' => [
                'source' => $effective['source'],
                'enabled' => $effective['enabled'],
                'active_version' => $active?->version,
                'pending_version' => $pending?->version,
                'lock_version' => $config?->lock_version ?? 0,
                'state' => $effective['state'],
                'updated_at' => $config?->updated_at?->toIso8601String(),
                'updated_by' => $config?->updated_by ? User::find($config->updated_by)?->name : null,
                'managed' => $config !== null,
            ],
            'missing_required' => $this->missingRequired($provider, $effective['values']),
            'config_summary' => $this->configSummary($fieldStatus, $this->health->summary($key)),
            'pending' => $pendingBlock,
            'dependencies' => $dependencies,
            'encryption_available' => $this->cipher->isAvailable(),
            'can_test' => (bool) ($provider->meta()['supports_test'] ?? false),
            'guide' => (new \App\Integrations\Guide\GuideBuilder())->build($provider),
            'functional' => app(FunctionalTestRunner::class)->descriptors($key),
            'environments' => method_exists($provider, 'environments') ? $provider->environments() : [],
            'status_detail' => $this->statusDetail($provider, $effective, $pending?->version),
        ];
    }

    /** Pending values decrypted in memory for presence comparison only; null when there is no pending version or it cannot be read. */
    private function pendingValuesOrNull(IntegrationProvider $provider, ?IntegrationVersion $pending): ?array
    {
        if ($pending === null) {
            return null;
        }
        try {
            return $this->decryptVersion($provider, $pending);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Field-level configuration status (never a value). state: active | pending | missing | optional.
     * change (only with a pending version): none | set | replace | clear. Presence of a pending secret is read from the
     * pending version itself, so a saved pending credential is never reported as missing.
     *
     * @param  array<string, mixed>  $active  effective (active) values
     * @param  array<string, bool>  $activeSecrets
     * @return array<string, array<string, mixed>>
     */
    private function fieldStatuses(IntegrationProvider $provider, array $active, array $activeSecrets, ?array $pending): array
    {
        $isSet = fn (Field $f, array $values, ?bool $secretFlag = null): bool => match (true) {
            $f->isSensitive() => $secretFlag ?? filled($values[$f->name] ?? null),
            $f->type === 'boolean' => true,
            default => filled($values[$f->name] ?? null),
        };
        $resulting = $pending ?? $active;
        $out = [];
        foreach ($provider->fields() as $field) {
            if (! $field->editable || $field->type === 'readonly') {
                continue;
            }
            $activeSet = $isSet($field, $active, $activeSecrets[$field->name] ?? null);
            $pendingSet = $pending !== null ? $isSet($field, $pending) : null;
            $change = null;
            if ($pending !== null) {
                $same = ($pending[$field->name] ?? null) == ($active[$field->name] ?? null);
                $change = match (true) {
                    $same => 'none',
                    $pendingSet && ! $activeSet => 'set',
                    $pendingSet => 'replace',
                    $activeSet => 'clear',
                    default => 'none',
                };
            }
            $rule = $field->visibleWhen;
            $applies = true;
            if ($rule) {
                $cur = $resulting[$rule['field']] ?? null;
                $applies = ! empty($rule['notEmpty']) ? filled($cur) : $cur === ($rule['equals'] ?? null);
            }
            $resultingSet = $pending !== null ? $pendingSet : $activeSet;
            $state = match (true) {
                $resultingSet && $change !== null && $change !== 'none' => 'pending',
                $resultingSet => 'active',
                $field->required && $applies => 'missing',
                default => 'optional',
            };
            $out[$field->name] = [
                'state' => $state,
                'required' => $field->required && $applies,
                'active_set' => $activeSet,
                'pending_set' => $pendingSet,
                'change' => $change,
            ];
        }

        return $out;
    }

    /** @param array<string, array<string, mixed>> $statuses */
    private function configSummary(array $statuses, array $health): array
    {
        $required = array_filter($statuses, fn ($s) => $s['required']);

        return [
            'required_total' => count($required),
            'required_configured' => count(array_filter($required, fn ($s) => $s['state'] !== 'missing')),
            'missing' => array_keys(array_filter($required, fn ($s) => $s['state'] === 'missing')),
            'pending_changes' => count(array_filter($statuses, fn ($s) => ($s['change'] ?? 'none') !== 'none')),
            'connection' => $health['status'] ?? 'not_tested',
        ];
    }

    /** Candidate (pending) values with secrets decrypted, in memory only; used by the functional test runner. */
    public function candidateValues(string $key, IntegrationVersion $version): array
    {
        return $this->decryptVersion($this->registry->get($key), $version);
    }

    /** The nine-state status with the exact next action (see IntegrationStatusResolver). */
    public function statusDetail(IntegrationProvider $provider, array $effective, ?int $pendingVersion = null): array
    {
        $key = $provider->key();
        $summary = $this->health->summary($key);
        $missing = $this->missingRequired($provider, $effective['values']);
        $hasAny = false;
        foreach ($provider->fields() as $field) {
            if ($field->editable && filled($effective['values'][$field->name] ?? null) && ! $this->isPlaceholder((string) $effective['values'][$field->name])) {
                $hasAny = true;
                break;
            }
        }
        $scopeDisabled = in_array(($provider->meta()['status'] ?? 'supported'), ['disabled', 'unsupported'], true);

        return (new IntegrationStatusResolver())->resolve($summary, $missing, $hasAny, $pendingVersion, $scopeDisabled);
    }

    // =========================================================== shared secrets (reveal / generate)

    /** Fields the provider's guide marks as secrets that must be pasted into an external console. */
    private function sharedSecretFields(IntegrationProvider $provider): array
    {
        return (new \App\Integrations\Guide\GuideBuilder())->build($provider)['shared_secret'];
    }

    /**
     * Returns a shared secret for copying into the provider console. Only fields the guide declares as shared
     * secrets can be revealed (never an API token issued by the provider). The caller has already re-authenticated;
     * the reveal itself is audited (field name only, never the value).
     */
    public function revealSecret(string $key, string $field, User $admin): string
    {
        $provider = $this->registry->get($key);
        if (! in_array($field, $this->sharedSecretFields($provider), true)) {
            throw new IntegrationException('This credential cannot be revealed.', 'not_revealable', 403);
        }
        $config = $this->config($key);
        $version = $config?->pending_version_id ? IntegrationVersion::find($config->pending_version_id) : null;
        $version ??= $config?->active_version_id ? IntegrationVersion::find($config->active_version_id) : null;
        $value = $version ? (string) ($this->decryptVersion($provider, $version)[$field] ?? '') : (string) ($this->settings->effective($key)['values'][$field] ?? '');
        if ($value === '') {
            throw new IntegrationException('No value is stored yet. Generate or enter one first.', 'no_value', 404);
        }
        $this->audit->log($key, 'reveal_secret', $admin, [$field]);

        return $value;
    }

    /** Creates a new random shared secret as a PENDING version (never active until tested and activated). Returns it once. */
    public function generateSecret(string $key, string $field, User $admin): array
    {
        $provider = $this->registry->get($key);
        if (! in_array($field, (new \App\Integrations\Guide\GuideBuilder())->build($provider)['generate'], true)) {
            throw new IntegrationException('A token cannot be generated for this field.', 'not_generatable', 403);
        }
        $value = bin2hex(random_bytes(24));
        $version = $this->savePending($key, [$field => $value], [], false, null, $admin);
        $this->audit->log($key, 'generate_secret', $admin, [$field], $version->version);

        return ['value' => $value, 'version' => $version->version];
    }

    /** @return array<string, mixed> */
    public function publicMeta(IntegrationProvider $provider): array
    {
        $meta = $provider->meta();
        $meta['key'] = $provider->key();
        $meta['dependencies'] = $provider->dependencies();

        return $meta;
    }

    /** @return array<int, array<string, mixed>> */
    public function versions(string $key, int $limit = 20): array
    {
        $env = $this->settings->environment();
        $audit = IntegrationAuditLog::where('integration_key', $key)->where('environment', $env)->where('action', 'save_pending')->get()->keyBy('config_version');

        return IntegrationVersion::where('integration_key', $key)->where('environment', $env)->orderByDesc('version')->limit($limit)->get()
            ->map(function (IntegrationVersion $v) use ($audit) {
                $row = $this->versionView($v);
                $row['changed_fields'] = (array) ($audit[$v->version]->changed_fields ?? []);

                return $row;
            })->all();
    }

    // =========================================================== pending configuration

    /**
     * Stores a new PENDING version. Nothing active changes.
     *
     * @param  array<string, mixed>  $input  submitted field => value
     * @param  array<int, string>  $clear  secrets to remove on purpose
     */
    public function savePending(string $key, array $input, array $clear, bool $confirmClear, ?int $expectedLock, User $admin): IntegrationVersion
    {
        $provider = $this->registry->get($key);
        $declared = $provider->fieldMap();

        $unknown = array_diff(array_keys($input), array_keys($declared));
        if ($unknown) {
            throw ValidationException::withMessages(['fields' => ['Unknown field(s): '.implode(', ', array_map(fn ($f) => (string) $f, $unknown))]]);
        }
        foreach (array_keys($input) as $name) {
            if (! $declared[$name]->editable || $declared[$name]->type === 'readonly') {
                throw ValidationException::withMessages([$name => ['This field is managed by the server and cannot be changed here.']]);
            }
        }
        foreach ($clear as $name) {
            if (! isset($declared[$name]) || ! $declared[$name]->isSensitive()) {
                throw ValidationException::withMessages(['clear' => ['Only credential fields can be cleared.']]);
            }
        }
        if ($clear && ! $confirmClear) {
            throw ValidationException::withMessages(['confirm_clear' => ['Clearing a credential must be confirmed.']]);
        }

        $this->validateValues($provider, $input);

        $this->ensureCipherIfSecrets($provider, $input, $clear);

        return DB::transaction(function () use ($key, $provider, $declared, $input, $clear, $expectedLock, $admin) {
            $config = $this->lockedConfig($key, $expectedLock);
            $effective = $this->settings->effective($key);

            // Edits accumulate on the saved-but-not-active version (e.g. a generated webhook token is kept when the
            // credentials are saved afterwards); with no pending version the base is the effective configuration.
            $pendingBase = $config->pending_version_id ? IntegrationVersion::where('id', $config->pending_version_id)->where('status', 'pending')->first() : null;
            $values = $pendingBase ? $this->decryptVersion($provider, $pendingBase) : $effective['values'];
            $changed = [];
            $newSecrets = [];
            foreach ($declared as $name => $field) {
                if (! array_key_exists($name, $input) && ! in_array($name, $clear, true)) {
                    continue;
                }
                if ($field->isSensitive()) {
                    $submitted = $input[$name] ?? null;
                    if (in_array($name, $clear, true)) {
                        $values[$name] = '';
                        $changed[] = $name;
                    } elseif (is_string($submitted) && $submitted !== '' && ! SecretMasker::looksMasked($submitted)) {
                        $values[$name] = $submitted;
                        $newSecrets[$name] = true;
                        $changed[] = $name;
                    } // blank or masked: the existing credential is kept
                } else {
                    $new = $this->normalize($field, $input[$name]);
                    if (($values[$name] ?? null) !== $new) {
                        $changed[] = $name;
                    }
                    $values[$name] = $new;
                }
            }

            $version = $this->createVersion($key, $provider, $values, array_values($clear), 'pending', $admin);
            // an older pending version is replaced (kept as history, never activated)
            if ($config->pending_version_id) {
                IntegrationVersion::where('id', $config->pending_version_id)->where('status', 'pending')->update(['status' => 'superseded', 'secrets_erased_at' => now(), 'secrets_encrypted' => null]);
            }
            $config->update(['pending_version_id' => $version->id, 'updated_by' => $admin->id, 'lock_version' => $config->lock_version + 1]);
            $this->audit->log($key, 'save_pending', $admin, $changed, $version->version);
            $this->health->markUntested($key, $this->activeVersionNumber($config));

            return $version;
        });
    }

    // =========================================================== testing

    public function test(string $key, string $target, User $admin, ?string $recipient = null): array
    {
        $provider = $this->registry->get($key);
        if (! ($provider->meta()['supports_test'] ?? false)) {
            return $this->testView(TestResult::make(HealthStatus::UNSUPPORTED, [TestResult::check('configuration', 'skipped', 'This integration has no connection test.')], null, null, 'No connection test.'), null);
        }

        $config = $this->config($key);
        $version = null;
        $isCandidate = false;
        if ($target === 'pending') {
            $version = $config?->pending_version_id ? IntegrationVersion::find($config->pending_version_id) : null;
            if (! $version) {
                throw new IntegrationException('There is no pending configuration to test.', 'no_pending', 422);
            }
            $isCandidate = true;
            $values = $this->decryptVersion($provider, $version);
        } else {
            $effective = $this->settings->effective($key);
            $values = $effective['values'];
            $version = $config?->active_version_id ? IntegrationVersion::find($config->active_version_id) : null;
            if (! $effective['enabled'] && ($provider->meta()['supports_enable'] ?? false)) {
                throw new IntegrationException('This integration is disabled.', 'disabled', 422);
            }
        }

        $secrets = [];
        foreach ($provider->fields() as $field) {
            if ($field->isSensitive() && filled($values[$field->name] ?? null)) {
                $secrets[] = (string) $values[$field->name];
            }
        }

        $context = new TestContext($values, $secrets, $this->guard, $version?->version, $recipient);
        try {
            $result = $provider->test($context);
        } catch (IntegrationException $e) {
            $result = TestResult::make($e->reason === 'ssrf_blocked' ? HealthStatus::NOT_CONFIGURED : HealthStatus::DEGRADED, [TestResult::check('network', 'failed', $e->getMessage())], null, 'INVALID_CONFIGURATION', $e->getMessage());
        } catch (Throwable $e) {
            $result = TestResult::make(HealthStatus::DEGRADED, [TestResult::check('network', 'failed', Redactor::clean($e->getMessage(), $secrets, 160))], null, 'UNKNOWN_ERROR', 'The test could not be completed.');
        }

        $actions = [];
        if (! $isCandidate) {
            $previous = IntegrationVersion::where('integration_key', $key)->where('environment', $this->settings->environment())->where('status', 'superseded')->orderByDesc('version')->first();
            $changed = $this->changedBetween($provider, $previous, $version);
            // A pending restart is only cleared by a successful test AFTER the restart; keep reporting it until then.
            $existing = IntegrationHealth::where('integration_key', $key)->where('environment', $this->settings->environment())->first();
            if ($existing && $existing->status === HealthStatus::RESTART_REQUIRED && ! $result->isSuccess()) {
                $result = TestResult::make(HealthStatus::RESTART_REQUIRED, $result->checks, $result->latencyMs, $result->errorCategory, $result->message);
            }
            unset($changed, $actions);
        }

        $this->health->record($key, $result, $version?->version, $version?->id, $isCandidate ? 'candidate' : 'manual', $admin, ! $isCandidate);
        if ($version) {
            $version->update(['test_status' => $result->status, 'tested_at' => now()]);
        }
        $this->audit->log($key, $isCandidate ? 'test_candidate' : 'test', $admin, [], $version?->version, $result->isSuccess() ? 'success' : 'failed', $result->message);

        return $this->testView($result, $version);
    }

    // =========================================================== activation

    public function activate(string $key, int $versionId, bool $approveUntested, ?int $expectedLock, User $admin): array
    {
        $provider = $this->registry->get($key);
        $version = IntegrationVersion::where('id', $versionId)->where('integration_key', $key)->where('environment', $this->settings->environment())->first();
        if (! $version || $version->status !== 'pending') {
            throw new IntegrationException('Only a pending configuration can be activated.', 'not_pending', 422);
        }
        $values = $this->decryptVersion($provider, $version);
        // A credential removed on purpose (and confirmed) is allowed to leave a required field empty: the
        // integration then simply reports "not configured" instead of silently using the environment.
        $cleared = (array) $version->cleared_fields;
        $missing = array_values(array_filter(
            $this->missingRequiredNames($provider, $values),
            fn ($name) => ! in_array($name, $cleared, true),
        ));
        if ($missing) {
            throw ValidationException::withMessages(['fields' => ['Required: '.implode(', ', $missing)]]);
        }

        $tested = $version->test_status;
        if ($tested !== HealthStatus::CONNECTED) {
            if (! in_array($tested, self::UNPROVEN, true) || ! $approveUntested) {
                $why = in_array($tested, self::UNPROVEN, true)
                    ? 'This configuration has not been verified. Test it, or approve activation without a successful test.'
                    : 'The last test of this configuration failed ('.$tested.'). Fix it and test again.';
                throw new IntegrationException($why, 'not_verified', 422);
            }
        }

        $previousActive = null;
        DB::transaction(function () use ($key, $version, $expectedLock, $admin, &$previousActive) {
            $config = $this->lockedConfig($key, $expectedLock);
            $previousActive = $config->active_version_id ? IntegrationVersion::find($config->active_version_id) : null;
            if ($previousActive) {
                $previousActive->update(['status' => 'superseded']);
            }
            $version->update(['status' => 'active', 'activated_at' => now()]);
            $config->update([
                'active_version_id' => $version->id,
                'pending_version_id' => $config->pending_version_id === $version->id ? null : $config->pending_version_id,
                'enabled' => $config->enabled ?? true,
                'source' => $config->source === 'imported' ? 'database' : 'database',
                'updated_by' => $admin->id,
                'lock_version' => $config->lock_version + 1,
            ]);
        });

        $changed = $this->changedBetween($provider, $previousActive, $version);
        $actions = $provider->requiredActions($changed);
        $this->settings->flush();
        $this->settings->bumpRevision();
        $this->settings->refresh(true);

        if (array_filter($actions, fn ($a) => in_array($a['type'], ['restart', 'rebuild'], true))) {
            $this->health->markRestartRequired($key, $version->version);
        } elseif ($version->test_status === HealthStatus::CONNECTED) {
            IntegrationHealth::updateOrCreate(
                ['integration_key' => $key, 'environment' => $this->settings->environment()],
                ['status' => HealthStatus::CONNECTED, 'config_version' => $version->version, 'last_tested_at' => $version->tested_at, 'last_success_at' => $version->tested_at, 'consecutive_failures' => 0, 'last_error_message' => null, 'last_error_category' => null],
            );
        } else {
            $this->health->markUntested($key, $version->version);
        }

        $this->audit->log($key, 'activate', $admin, $changed, $version->version, 'success', $approveUntested && $tested !== HealthStatus::CONNECTED ? 'Activated with explicit approval (untested).' : null);

        return ['required_actions' => $actions, 'version' => $version->version];
    }

    public function setEnabled(string $key, bool $enabled, ?int $expectedLock, User $admin): void
    {
        $provider = $this->registry->get($key);
        if (! ($provider->meta()['supports_enable'] ?? false)) {
            throw new IntegrationException('This integration cannot be enabled or disabled from here.', 'not_switchable', 422);
        }
        $this->ensureManaged($key, $admin);

        DB::transaction(function () use ($key, $enabled, $expectedLock, $admin) {
            $config = $this->lockedConfig($key, $expectedLock);
            $config->update(['enabled' => $enabled, 'updated_by' => $admin->id, 'lock_version' => $config->lock_version + 1]);
        });
        $this->settings->flush();
        $this->settings->bumpRevision();
        $this->settings->refresh(true);
        $this->audit->log($key, $enabled ? 'enable' : 'disable', $admin, ['enabled'], $this->activeVersionNumber($this->config($key)));
    }

    public function rollback(string $key, int $versionId, ?int $expectedLock, User $admin): void
    {
        $target = IntegrationVersion::where('id', $versionId)->where('integration_key', $key)->where('environment', $this->settings->environment())->first();
        if (! $target || $target->status !== 'superseded' || $target->secrets_erased_at || $target->activated_at === null) {
            throw new IntegrationException('Only a previously active, non-revoked version whose credentials are still retained can be restored.', 'not_restorable', 422);
        }

        DB::transaction(function () use ($key, $target, $expectedLock, $admin) {
            $config = $this->lockedConfig($key, $expectedLock);
            if ($config->active_version_id) {
                IntegrationVersion::where('id', $config->active_version_id)->update(['status' => 'superseded']);
            }
            $target->update(['status' => 'active', 'activated_at' => now()]);
            $config->update(['active_version_id' => $target->id, 'updated_by' => $admin->id, 'lock_version' => $config->lock_version + 1]);
        });
        $this->settings->flush();
        $this->settings->bumpRevision();
        $this->settings->refresh(true);
        $this->health->markUntested($key, $target->version);
        $this->audit->log($key, 'rollback', $admin, [], $target->version);
    }

    /** Permanently erases a version's credentials (for example after a leak). An active version cannot be revoked. */
    public function revoke(string $key, int $versionId, User $admin): void
    {
        $version = IntegrationVersion::where('id', $versionId)->where('integration_key', $key)->where('environment', $this->settings->environment())->first();
        if (! $version) {
            throw new IntegrationException('Unknown version.', 'unknown_version', 404);
        }
        if ($version->status === 'active') {
            throw new IntegrationException('The active version cannot be revoked. Activate or roll back to another version first.', 'active_version', 422);
        }
        $version->update(['status' => 'revoked', 'secrets_encrypted' => null, 'secret_masks' => null, 'secrets_erased_at' => now()]);
        $this->audit->log($key, 'revoke', $admin, [], $version->version);
    }

    // =========================================================== environment import

    /**
     * What an import would do, field names only. Never contains a value.
     *
     * @return array<string, mixed>
     */
    public function planImport(string $key): array
    {
        $provider = $this->registry->get($key);
        $values = $this->settings->baselineValues($key);
        $config = $this->config($key);
        $plan = ['key' => $key, 'already_managed' => (bool) $config?->active_version_id, 'will_import' => [], 'ignored_empty' => [], 'ignored_placeholder' => []];
        foreach ($provider->fields() as $field) {
            if ($field->configPath === null) {
                continue;
            }
            $value = $values[$field->name] ?? null;
            if ($value === null || $value === '' || $value === []) {
                $plan['ignored_empty'][] = $field->name;
            } elseif ($field->isSensitive() && $this->isPlaceholder((string) $value)) {
                $plan['ignored_placeholder'][] = $field->name;
            } else {
                $plan['will_import'][] = $field->name;
            }
        }

        return $plan;
    }

    /** Takes over an integration from the server environment: snapshot -> active version 1. Idempotent. */
    public function ensureManaged(string $key, ?User $admin, string $source = 'imported'): ?IntegrationVersion
    {
        $provider = $this->registry->get($key);
        $config = $this->config($key);
        if ($config?->active_version_id) {
            return IntegrationVersion::find($config->active_version_id);
        }

        $values = $this->settings->baselineValues($key);
        foreach ($provider->fields() as $field) {
            if ($field->isSensitive() && (! filled($values[$field->name] ?? null) || $this->isPlaceholder((string) ($values[$field->name] ?? '')))) {
                $values[$field->name] = '';
            }
        }

        return DB::transaction(function () use ($key, $provider, $values, $admin, $source) {
            $config = IntegrationConfig::firstOrCreate(
                ['integration_key' => $key, 'environment' => $this->settings->environment()],
                ['enabled' => null, 'source' => 'environment', 'lock_version' => 1, 'schema_version' => (int) ($provider->meta()['schema_version'] ?? 1)],
            );
            $config = IntegrationConfig::whereKey($config->id)->lockForUpdate()->first();
            if ($config->active_version_id) {
                return IntegrationVersion::find($config->active_version_id);
            }
            $enabled = $provider->envEnabled($this->settings->baselineValues($key));
            $version = $this->createVersion($key, $provider, $values, [], 'active', $admin, $source);
            $version->update(['activated_at' => now(), 'source' => $source]);
            $config->update(['active_version_id' => $version->id, 'enabled' => $enabled, 'source' => $source === 'imported' ? 'imported' : 'database', 'updated_by' => $admin?->id, 'lock_version' => $config->lock_version + 1]);
            $this->audit->log($key, 'import_env', $admin, array_keys(array_filter($values, fn ($v) => filled($v))), $version->version);
            $this->settings->flush();
            $this->settings->bumpRevision();

            return $version;
        });
    }

    // =========================================================== internals

    private function config(string $key): ?IntegrationConfig
    {
        return IntegrationConfig::where('integration_key', $key)->where('environment', $this->settings->environment())->first();
    }

    /** Row-locked config with an optimistic concurrency check; created on first use. */
    private function lockedConfig(string $key, ?int $expectedLock): IntegrationConfig
    {
        $env = $this->settings->environment();
        $existed = IntegrationConfig::where('integration_key', $key)->where('environment', $env)->exists();
        IntegrationConfig::firstOrCreate(['integration_key' => $key, 'environment' => $env], ['enabled' => null, 'source' => 'environment', 'lock_version' => 1, 'schema_version' => (int) ($this->registry->get($key)->meta()['schema_version'] ?? 1)]);
        $config = IntegrationConfig::where('integration_key', $key)->where('environment', $env)->lockForUpdate()->first();

        // The page reads lock_version 0 for an integration that has no record yet (it is created just now):
        // that is the expected state, not a conflict.
        if (! $existed && $expectedLock === 0) {
            $expectedLock = null;
        }
        if ($expectedLock !== null && (int) $config->lock_version !== $expectedLock) {
            throw new IntegrationException('This integration was changed by someone else. Reload and try again.', 'conflict', 409);
        }

        return $config;
    }

    private function createVersion(string $key, IntegrationProvider $provider, array $values, array $cleared, string $status, ?User $admin, string $source = 'database'): IntegrationVersion
    {
        $env = $this->settings->environment();
        $next = ((int) IntegrationVersion::where('integration_key', $key)->where('environment', $env)->max('version')) + 1;

        $settings = [];
        $envelopes = [];
        $masks = [];
        foreach ($provider->fields() as $field) {
            if ($field->configPath === null && $field->type === 'readonly') {
                continue;
            }
            if ($field->isSensitive()) {
                $secret = (string) ($values[$field->name] ?? '');
                if ($secret !== '') {
                    $envelopes[$field->name] = $this->cipher->encrypt($secret, $this->settings->context($key, $field->name, $next));
                    $masks[$field->name] = SecretMasker::mask($secret);
                }
            } elseif ($field->type !== 'readonly') {
                $settings[$field->name] = $values[$field->name] ?? $field->default;
            }
        }

        return IntegrationVersion::create([
            'integration_key' => $key, 'environment' => $env, 'version' => $next, 'status' => $status,
            'settings' => $settings, 'secrets_encrypted' => $envelopes ? json_encode($envelopes) : null,
            'secret_masks' => $masks, 'cleared_fields' => $cleared ?: null,
            'encryption_key_version' => $envelopes ? $this->cipher->currentKeyVersion() : null,
            'source' => $source, 'created_by' => $admin?->id,
        ]);
    }

    /** @return array<string, mixed> field => value with secrets decrypted (in memory only) */
    private function decryptVersion(IntegrationProvider $provider, IntegrationVersion $version): array
    {
        $values = $this->settings->baselineValues($provider->key());
        $settings = (array) $version->settings;
        $secrets = $version->secrets_encrypted ? json_decode($version->secrets_encrypted, true) : [];
        foreach ($provider->fields() as $field) {
            if ($field->isSensitive()) {
                $values[$field->name] = isset($secrets[$field->name])
                    ? $this->cipher->decrypt($secrets[$field->name], $this->settings->context($provider->key(), $field->name, (int) $version->version))
                    : '';
            } elseif (array_key_exists($field->name, $settings)) {
                $values[$field->name] = $settings[$field->name];
            }
        }

        return $values;
    }

    /** @return array<int, string> names of fields that changed between two versions (null = environment) */
    private function changedBetween(IntegrationProvider $provider, ?IntegrationVersion $from, ?IntegrationVersion $to): array
    {
        if (! $to) {
            return [];
        }
        $changed = [];
        $a = (array) ($from?->settings ?? []);
        $b = (array) $to->settings;
        $maskA = (array) ($from?->secret_masks ?? []);
        $maskB = (array) $to->secret_masks;
        foreach ($provider->fields() as $field) {
            if ($field->isSensitive()) {
                if (($maskA[$field->name] ?? null) !== ($maskB[$field->name] ?? null) || ($from === null && isset($maskB[$field->name]))) {
                    $changed[] = $field->name;
                } elseif ($from && $to->source === 'database' && $to->status !== 'active') {
                    // identical masks but a re-entered secret still counts as changed when it was submitted
                }
            } elseif (($a[$field->name] ?? null) !== ($b[$field->name] ?? null)) {
                $changed[] = $field->name;
            }
        }

        return $changed;
    }

    /** @return array<string, mixed> */
    private function versionView(IntegrationVersion $v): array
    {
        return [
            'id' => $v->id, 'version' => $v->version, 'status' => $v->status, 'source' => $v->source,
            'test_status' => $v->test_status, 'tested_at' => $v->tested_at?->toIso8601String(),
            'created_at' => $v->created_at?->toIso8601String(), 'activated_at' => $v->activated_at?->toIso8601String(),
            'created_by' => $v->created_by ? User::find($v->created_by)?->name : null,
            'secrets_retained' => $v->secrets_erased_at === null && $v->secrets_encrypted !== null,
            'restorable' => $v->status === 'superseded' && $v->secrets_erased_at === null && $v->activated_at !== null,
        ];
    }

    /** @return array<string, mixed> */
    private function testView(TestResult $result, ?IntegrationVersion $version): array
    {
        return [
            'status' => $result->status, 'checks' => $result->checks, 'latency_ms' => $result->latencyMs,
            'error_category' => $result->errorCategory, 'message' => $result->message,
            'version' => $version?->version, 'tested_at' => now()->toIso8601String(),
        ];
    }

    private function activeVersionNumber(?IntegrationConfig $config): ?int
    {
        return $config?->active_version_id ? IntegrationVersion::find($config->active_version_id)?->version : null;
    }

    /** @return array<int, string> */
    private function missingRequired(IntegrationProvider $provider, array $values): array
    {
        $missing = [];
        foreach ($provider->fields() as $field) {
            if ($field->required && $field->editable && ! filled($values[$field->name] ?? null)) {
                $missing[] = $field->label;
            }
        }

        return $missing;
    }

    /** @return array<int, string> field NAMES that are required and empty */
    private function missingRequiredNames(IntegrationProvider $provider, array $values): array
    {
        $missing = [];
        foreach ($provider->fields() as $field) {
            if ($field->required && $field->editable && ! filled($values[$field->name] ?? null)) {
                $missing[] = $field->name;
            }
        }

        return $missing;
    }

    private function isPlaceholder(string $value): bool
    {
        $v = strtolower(trim($value));

        return $v === '' || preg_match('/^(your|change|example|placeholder|xxx+|null|none|todo|test-key|stub)/', $v) === 1 || preg_match('/^(.)\1{5,}$/', $v) === 1;
    }

    private function readonlyValue(string $key, Field $field): mixed
    {
        return match ($key.'.'.$field->name) {
            'google_oauth.redirect_uri' => config('services.google.redirect'),
            'reverb.host' => config('broadcasting.connections.reverb.options.host'),
            'reverb.port' => config('broadcasting.connections.reverb.options.port'),
            'reverb.scheme' => config('broadcasting.connections.reverb.options.scheme'),
            'reverb.server_port' => config('reverb.servers.reverb.port'),
            'gemini.base_url' => config('services.gemini.base_url'),
            'openai.base_url' => config('services.openai.base_url'),
            'webxceed.endpoint' => config('services.talimi_email.endpoint'),
            'whatsapp_green_api.api_url' => config('services.whatsapp.api_url'),
            'zoom.api_url' => config('services.zoom.api_url'),
            default => null,
        };
    }

    /** @param array<string, mixed> $input */
    private function validateValues(IntegrationProvider $provider, array $input): void
    {
        $rules = [];
        $data = [];
        foreach ($provider->fieldMap() as $name => $field) {
            if (! array_key_exists($name, $input)) {
                continue;
            }
            $data[$name] = $input[$name];
            $rules[$name] = $this->rulesFor($field);
            if ($field->type === 'multiselect') {
                $rules[$name.'.*'] = ['string', Rule::in(array_column($field->options, 'value'))];
            }
        }
        Validator::make($data, $rules)->validate();

        $extra = $provider->extraValidation(array_merge($this->settings->effective($provider->key())['values'], $data));
        if ($extra) {
            throw ValidationException::withMessages($extra);
        }
    }

    /** @return array<int, mixed> */
    private function rulesFor(Field $field): array
    {
        $rules = match ($field->type) {
            'secret', 'password' => ['nullable', 'string', 'max:4096'],
            'email' => ['nullable', 'email', 'max:190'],
            'url' => ['nullable', 'url:https', 'max:500'],
            'number' => array_filter(['nullable', 'numeric', $field->min !== null ? 'min:'.$field->min : null, $field->max !== null ? 'max:'.$field->max : null]),
            'boolean' => ['nullable', 'boolean'],
            'select', 'radio' => ['nullable', Rule::in(array_column($field->options, 'value'))],
            'multiselect' => ['nullable', 'array', 'max:100'],
            'model' => ['nullable', 'string', 'max:120', 'regex:/^[A-Za-z0-9._\-\/:]+$/'],
            'csv' => ['nullable', 'string', 'max:500', 'regex:/^[A-Za-z0-9._\-\/:, ]*$/'],
            default => ['nullable', 'string', 'max:255'],
        };

        return array_merge($rules, $field->rules);
    }

    private function normalize(Field $field, mixed $value): mixed
    {
        return match ($field->type) {
            'number' => $value === null || $value === '' ? ($field->default ?? 0) : $value + 0,
            'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'multiselect' => array_values((array) $value),
            'csv' => trim((string) $value, ', '),
            default => is_string($value) ? trim($value) : $value,
        };
    }

    private function ensureCipherIfSecrets(IntegrationProvider $provider, array $input, array $clear): void
    {
        foreach ($provider->fields() as $field) {
            if ($field->isSensitive() && (isset($input[$field->name]) || in_array($field->name, $clear, true)) && ! $this->cipher->isAvailable()) {
                // a carried-forward secret also needs re-encryption under the new version
                throw new IntegrationException('The integration encryption key is not configured on the server, so credentials cannot be stored.', 'encryption_unavailable', 503);
            }
        }
        // even a non-secret change creates a version that re-encrypts the carried secrets
        $effective = $this->settings->effective($provider->key());
        foreach ($provider->fields() as $field) {
            if ($field->isSensitive() && filled($effective['values'][$field->name] ?? null) && ! $this->cipher->isAvailable()) {
                throw new IntegrationException('The integration encryption key is not configured on the server, so this integration cannot be edited yet.', 'encryption_unavailable', 503);
            }
        }
    }
}
