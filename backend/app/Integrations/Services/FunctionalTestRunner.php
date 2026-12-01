<?php

namespace App\Integrations\Services;

use App\Integrations\Contracts\IntegrationProvider;
use App\Integrations\DTOs\HealthStatus;
use App\Integrations\DTOs\TestResult;
use App\Integrations\Exceptions\IntegrationException;
use App\Integrations\Providers\AbstractProvider;
use App\Integrations\Registry\IntegrationRegistry;
use App\Integrations\Security\EndpointGuard;
use App\Integrations\Security\Redactor;
use App\Models\IntegrationConfig;
use App\Models\IntegrationHealth;
use App\Models\IntegrationVersion;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Admin functional testing center. A functional test does REAL work against the provider (sends an e-mail, asks a model,
 * writes and deletes an isolated object ...), unlike the connection test which only proves credentials.
 *
 * Rules enforced here, not in the providers:
 *  - the input is validated against the descriptor (type, length, allowed options); unknown fields are rejected;
 *  - ACTIVE or PENDING values are used in memory only; a test never activates anything and a pending test never touches
 *    the live integration or its health;
 *  - every run is rate limited per administrator and integration, and audited (test id and outcome, never the payload);
 *  - only the sanitized checks, duration and status are stored as history (no prompt, message body or response text);
 *  - a passing test that PROVES the real flow (descriptor `proves_end_to_end`) is recorded as end-to-end evidence for the
 *    ACTIVE configuration, which is the only way an integration can become "operational".
 */
class FunctionalTestRunner
{
    public function __construct(
        private readonly IntegrationRegistry $registry,
        private readonly IntegrationSettingsService $settings,
        private readonly IntegrationManager $manager,
        private readonly IntegrationHealthService $health,
        private readonly IntegrationAudit $audit,
        private readonly EndpointGuard $guard,
    ) {
    }

    /** Descriptors for the UI (no values, no secrets). @return array<int, array<string, mixed>> */
    public function descriptors(string $key): array
    {
        $provider = $this->registry->get($key);
        if (! $provider instanceof AbstractProvider) {
            return [];
        }
        $values = $this->settings->effective($key)['values'];
        $list = $provider->functionalTests($values);

        // a pending configuration may offer other models/options: show the union so it can be tested
        $config = IntegrationConfig::where('integration_key', $key)->where('environment', $this->settings->environment())->first();
        $pending = $config?->pending_version_id ? IntegrationVersion::find($config->pending_version_id) : null;
        if ($pending) {
            $other = collect($provider->functionalTests($this->manager->candidateValues($key, $pending)))->keyBy('id');
            foreach ($list as $i => $d) {
                foreach ($d['inputs'] ?? [] as $j => $input) {
                    if (($input['type'] ?? '') === 'select' && isset($other[$d['id']]['inputs'][$j]['options'])) {
                        $merged = collect(array_merge($input['options'] ?? [], $other[$d['id']]['inputs'][$j]['options']))->unique('value')->values()->all();
                        $list[$i]['inputs'][$j]['options'] = $merged;
                        $list[$i]['inputs'][$j]['default'] ??= $merged[0]['value'] ?? null;
                    }
                }
            }
        }

        return array_map(fn (array $d) => $this->publicDescriptor($d), $list);
    }

    /** @param array<string, mixed> $d */
    private function publicDescriptor(array $d): array
    {
        return [
            'id' => $d['id'],
            'title' => $d['title'],
            'description' => $d['description'] ?? '',
            'kind' => $d['kind'] ?? 'server',
            'writes' => (bool) ($d['writes'] ?? false),
            'proves_end_to_end' => (bool) ($d['proves_end_to_end'] ?? false),
            'inputs' => array_values($d['inputs'] ?? []),
            'targets' => $d['targets'] ?? ['active', 'pending'],
            'limit' => $d['limit'] ?? ['attempts' => 5, 'minutes' => 10],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed> the test view (status, checks, duration ...)
     */
    public function run(string $key, string $testId, string $target, array $input, User $admin): array
    {
        $provider = $this->registry->get($key);
        $static = $provider instanceof AbstractProvider ? collect($provider->functionalTests([]))->firstWhere('id', $testId) : null;
        if (! $static) {
            throw new IntegrationException('This functional test does not exist.', 'unknown_test', 404);
        }
        if (! in_array($target, $static['targets'] ?? ['active', 'pending'], true)) {
            throw new IntegrationException('This test can only run against the '.implode(' or ', $static['targets']).' configuration.', 'bad_target', 422);
        }
        if (($static['kind'] ?? 'server') !== 'server' && ($static['kind'] ?? '') !== 'attestation') {
            throw new IntegrationException('This test runs in the browser.', 'browser_test', 422);
        }

        // ---- values for the chosen configuration (pending = candidate, in memory only)
        $config = IntegrationConfig::where('integration_key', $key)->where('environment', $this->settings->environment())->first();
        $candidate = $target === 'pending';
        if ($candidate) {
            $version = $config?->pending_version_id ? IntegrationVersion::find($config->pending_version_id) : null;
            if (! $version) {
                throw new IntegrationException('There is no pending configuration to test.', 'no_pending', 422);
            }
            $values = $this->manager->candidateValues($key, $version);
        } else {
            $effective = $this->settings->effective($key);
            $values = $effective['values'];
            $version = $config?->active_version_id ? IntegrationVersion::find($config->active_version_id) : null;
            if (! $effective['enabled'] && ($provider->meta()['supports_enable'] ?? false)) {
                throw new IntegrationException('This integration is disabled.', 'disabled', 422);
            }
        }

        // options such as the model list come from the values under test
        $descriptor = collect($provider->functionalTests($values))->firstWhere('id', $testId);
        $clean = $this->validate($descriptor, $input);
        $this->throttle($key, $testId, $descriptor, $admin, $clean);

        $secrets = [];
        foreach ($provider->fields() as $field) {
            if ($field->isSensitive() && filled($values[$field->name] ?? null)) {
                $secrets[] = (string) $values[$field->name];
            }
        }

        $context = new TestContext($values, $secrets, $this->guard, $version?->version, null);
        $started = microtime(true);
        try {
            $result = $provider->runFunctional($testId, $context, $clean, $admin);
        } catch (IntegrationException $e) {
            throw $e;
        } catch (Throwable $e) {
            $result = TestResult::make(HealthStatus::DEGRADED, [TestResult::check('network', 'failed', Redactor::clean($e->getMessage(), $secrets, 160))], (int) round((microtime(true) - $started) * 1000), 'UNKNOWN_ERROR', 'The test could not be completed.');
        }
        if ($result->latencyMs === null) {
            $result = TestResult::make($result->status, $result->checks, (int) round((microtime(true) - $started) * 1000), $result->errorCategory, $result->message);
        }

        // history never updates the live health; only the explicit evidence path below may
        $this->health->record($key, $result, $version?->version, $version?->id, (string) ($descriptor['trigger'] ?? 'func'), $admin, false);
        $this->audit->log($key, 'functional_test', $admin, [$testId], $version?->version, $result->isSuccess() ? 'success' : 'failed', $result->message);

        $evidence = false;
        if (! $candidate && $result->isSuccess() && ($descriptor['proves_end_to_end'] ?? false)) {
            $evidence = $this->recordEvidence($key, $version?->version, $result);
        }

        return [
            'test' => $testId,
            'status' => $result->status,
            'checks' => $result->checks,
            'latency_ms' => $result->latencyMs,
            'message' => $result->message,
            'target' => $target,
            'version' => $version?->version,
            'tested_at' => now()->toIso8601String(),
            'evidence_recorded' => $evidence,
        ];
    }

    /** Marks the end_to_end check of the ACTIVE configuration as proven (only when the connection test of this version passed). */
    private function recordEvidence(string $key, ?int $version, TestResult $result): bool
    {
        $env = $this->settings->environment();
        $health = IntegrationHealth::where('integration_key', $key)->where('environment', $env)->first();
        // a passing functional test has itself authenticated against this configuration version
        if ($health && $health->config_version !== null && $version !== null && (int) $health->config_version !== (int) $version) {
            return false;
        }
        // Prefer the flow-specific proof over a generic earlier check (e.g. authorization).
        $preferred = ['drive_import', 'summary_generation', 'calendar_roundtrip', 'object_roundtrip', 'inbox_delivery', 'websocket', 'model_response', 'webhook', 'drive_read', 'event_delete', 'end_to_end', 'authorization'];
        $ok = collect($result->checks)->filter(fn ($c) => ($c['status'] ?? '') === 'ok');
        $proof = collect($preferred)->map(fn ($name) => $ok->firstWhere('name', $name))->first(fn ($c) => $c !== null);
        $message = (string) ($proof['message'] ?? 'Proven by a functional test.');
        $checks = collect((array) ($health?->checks ?? []))->reject(fn ($c) => ($c['name'] ?? '') === 'end_to_end')->values()->all();
        $checks[] = TestResult::check('end_to_end', 'ok', $message);
        // Persist even when no connection-test health row exists yet (functional proof alone may create it).
        IntegrationHealth::updateOrCreate(
            ['integration_key' => $key, 'environment' => $env],
            [
                'status' => HealthStatus::CONNECTED,
                'config_version' => $version ?? $health?->config_version,
                'last_tested_at' => now(),
                'last_success_at' => now(),
                'consecutive_failures' => 0,
                'checks' => $checks,
            ],
        );

        return true;
    }

    /** @param array<string, mixed> $descriptor @param array<string, mixed> $input @return array<string, mixed> */
    private function validate(array $descriptor, array $input): array
    {
        $declared = [];
        foreach ($descriptor['inputs'] ?? [] as $spec) {
            $declared[$spec['name']] = $spec;
        }
        $unknown = array_diff(array_keys($input), array_keys($declared));
        if ($unknown) {
            throw new IntegrationException('Unknown input: '.implode(', ', array_map('strval', $unknown)), 'bad_input', 422);
        }
        $clean = [];
        foreach ($declared as $name => $spec) {
            $value = $input[$name] ?? ($spec['default'] ?? null);
            if (is_string($value)) {
                $value = trim($value);
            }
            $empty = $value === null || $value === '';
            if ($empty && ($spec['required'] ?? false)) {
                throw new IntegrationException('The field "'.($spec['label'] ?? $name).'" is required.', 'bad_input', 422);
            }
            if ($empty) {
                $clean[$name] = null;

                continue;
            }
            $type = $spec['type'] ?? 'text';
            if ($type === 'email' && ! filter_var($value, FILTER_VALIDATE_EMAIL)) {
                throw new IntegrationException('Enter a valid e-mail address.', 'bad_input', 422);
            }
            if ($type === 'number' && ! is_numeric($value)) {
                throw new IntegrationException('The field "'.($spec['label'] ?? $name).'" must be a number.', 'bad_input', 422);
            }
            if ($type === 'select' && ! in_array((string) $value, array_map(fn ($o) => (string) $o['value'], $spec['options'] ?? []), true)) {
                throw new IntegrationException('Choose one of the offered values for "'.($spec['label'] ?? $name).'".', 'bad_input', 422);
            }
            if (is_string($value) && mb_strlen($value) > (int) ($spec['max'] ?? 500)) {
                throw new IntegrationException('The field "'.($spec['label'] ?? $name).'" is too long.', 'bad_input', 422);
            }
            // no control characters (header injection in subjects, etc.)
            if (is_string($value) && preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $value) === 1) {
                throw new IntegrationException('The field "'.($spec['label'] ?? $name).'" contains invalid characters.', 'bad_input', 422);
            }
            if ($type === 'email' || ($spec['name'] ?? '') === 'subject') {
                if (preg_match('/[\r\n]/', (string) $value) === 1) {
                    throw new IntegrationException('Line breaks are not allowed here.', 'bad_input', 422);
                }
            }
            $clean[$name] = $type === 'number' ? $value + 0 : $value;
        }

        return $clean;
    }

    /** Per administrator and integration limit, plus a per-recipient limit for tests that send e-mail. */
    private function throttle(string $key, string $testId, array $descriptor, User $admin, array $clean): void
    {
        $limit = $descriptor['limit'] ?? ['attempts' => 5, 'minutes' => 10];
        $bucket = 'integrations:functional:'.$admin->id.':'.$key.':'.$testId;
        $recipientBucket = ! empty($clean['recipient']) ? 'integrations:functional:recipient:'.sha1(strtolower((string) $clean['recipient'])) : null;
        // a hard daily ceiling for the whole platform: a test center must never become a mail or AI relay
        $daily = 'integrations:functional:daily:'.$key;

        // check everything first, then count: a refused request must not use up the other budgets
        if (RateLimiter::tooManyAttempts($bucket, (int) $limit['attempts'])) {
            throw new IntegrationException('Too many tests. Try again in '.max(1, (int) ceil(RateLimiter::availableIn($bucket) / 60)).' minute(s).', 'rate_limited', 429);
        }
        if ($recipientBucket && RateLimiter::tooManyAttempts($recipientBucket, 3)) {
            throw new IntegrationException('This address already received several test e-mails. Try again in an hour.', 'rate_limited', 429);
        }
        if (RateLimiter::tooManyAttempts($daily, 200)) {
            throw new IntegrationException('The daily limit of functional tests for this integration was reached.', 'rate_limited', 429);
        }
        RateLimiter::hit($bucket, (int) $limit['minutes'] * 60);
        if ($recipientBucket) {
            RateLimiter::hit($recipientBucket, 3600);
        }
        RateLimiter::hit($daily, 86_400);
    }

    /** Records the outcome of a browser/interactive test run by the controller (the SERVER judged it). Returns whether end-to-end evidence was recorded. */
    public function recordBrowserResult(string $key, string $trigger, string $testId, TestResult $result, User $admin, bool $proves): bool
    {
        $config = IntegrationConfig::where('integration_key', $key)->where('environment', $this->settings->environment())->first();
        $version = $config?->active_version_id ? IntegrationVersion::find($config->active_version_id) : null;
        $this->health->record($key, $result, $version?->version, $version?->id, $trigger, $admin, false);
        $this->audit->log($key, 'functional_test', $admin, [$testId], $version?->version, $result->isSuccess() ? 'success' : 'failed', $result->message);

        return $proves && $result->isSuccess() ? $this->recordEvidence($key, $version?->version, $result) : false;
    }
}
