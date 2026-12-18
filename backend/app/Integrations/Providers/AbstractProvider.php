<?php

namespace App\Integrations\Providers;

use App\Integrations\Contracts\IntegrationProvider;
use App\Integrations\DTOs\ErrorCategory;
use App\Integrations\DTOs\Field;
use App\Integrations\DTOs\HealthStatus;
use App\Integrations\DTOs\TestResult;
use App\Integrations\Security\Redactor;
use App\Integrations\Services\TestContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;

/**
 * Shared behaviour. A concrete provider declares its fields (with the Laravel config path each one feeds)
 * and a test; applying values to the configuration, "configured" detection and disabling come from here.
 */
abstract class AbstractProvider implements IntegrationProvider
{
    /** Config key holding an on/off flag for this integration, when the existing code has one. */
    protected ?string $enabledPath = null;

    public function dependencies(): array
    {
        return [];
    }

    /**
     * Functional tests this provider supports (see FunctionalTestRunner). Each descriptor: id, title, description,
     * kind (server|browser|attestation), writes, proves_end_to_end, trigger (<= 16 chars), limit {attempts, minutes},
     * targets, inputs [{name,label,type: text|email|textarea|select|number,required,max,default,options}].
     *
     * @param  array<string, mixed>  $values  effective values (to offer configured models etc.)
     * @return array<int, array<string, mixed>>
     */
    public function functionalTests(array $values = []): array
    {
        return [];
    }

    /**
     * Optional: independent environments (for example test and live) with a machine-readable status per environment, rendered by the
     * shared Admin panel. Rows carry codes and states only; the browser supplies the EN/AR/HE text. Never contains a credential.
     *
     * @return array<int, array<string, mixed>>
     */
    public function environments(): array
    {
        return [];
    }

    /** Runs one SERVER functional test with the candidate/active values in the context. */
    public function runFunctional(string $id, TestContext $context, array $input, \App\Models\User $admin): TestResult
    {
        throw new \App\Integrations\Exceptions\IntegrationException('This functional test does not exist.', 'unknown_test', 404);
    }

    /**
     * Provider-specific validation beyond the field rules (for example an approved host list).
     *
     * @param  array<string, mixed>  $values
     * @return array<string, array<int, string>> field => messages
     */
    public function extraValidation(array $values): array
    {
        return [];
    }

    public function envEnabled(array $values): bool
    {
        if ($this->enabledPath !== null) {
            return (bool) config($this->enabledPath);
        }

        return $this->isConfigured($values);
    }

    public function isConfigured(array $values): bool
    {
        foreach ($this->fields() as $field) {
            if ($field->required && $field->editable && ! $this->filled($values[$field->name] ?? null)) {
                return false;
            }
        }

        return true;
    }

    public function apply(array $values, bool $enabled): void
    {
        foreach ($this->fields() as $field) {
            if ($field->configPath === null) {
                continue;
            }
            $value = $values[$field->name] ?? $field->default;
            if (! $enabled && $field->isSensitive()) {
                $value = '';
            }
            config([$field->configPath => $this->coerce($field, $value)]);
        }

        if ($this->enabledPath !== null) {
            config([$this->enabledPath => $enabled]);
        }
    }

    public function requiredActions(array $changedFields): array
    {
        $actions = [];
        foreach ($this->fields() as $field) {
            if (! in_array($field->name, $changedFields, true)) {
                continue;
            }
            if ($field->activation === 'restart') {
                $actions['restart'] = ['type' => 'restart', 'message' => 'A server process must be restarted before "'.$field->label.'" is active.'];
            } elseif ($field->activation === 'rebuild') {
                $actions['rebuild'] = ['type' => 'rebuild', 'message' => 'The web front end must be rebuilt/redeployed before "'.$field->label.'" is active.'];
            } elseif ($field->activation === 'external') {
                $actions['external-'.$field->name] = ['type' => 'external', 'message' => $field->setup ?: 'An external change is needed for "'.$field->label.'".'];
            }
        }

        return array_values($actions);
    }

    /** @return array<string, Field> keyed by name */
    public function fieldMap(): array
    {
        $map = [];
        foreach ($this->fields() as $field) {
            $map[$field->name] = $field;
        }

        return $map;
    }

    /** Standard mapping of a provider HTTP response onto a TestResult. */
    protected function fromResponse(Response $response, array $checks, int $ms, array $secrets, string $authCheck = 'authentication'): TestResult
    {
        if ($response->successful()) {
            return TestResult::make(HealthStatus::CONNECTED, $checks, $ms);
        }

        $category = ErrorCategory::fromHttp($response->status());
        $checks[] = TestResult::check($authCheck, 'failed', Redactor::clean('HTTP '.$response->status().' '.$this->safeBody($response), $secrets, 160));

        return TestResult::make(ErrorCategory::toHealthStatus($category), $checks, $ms, $category, 'The provider answered with HTTP '.$response->status().'.');
    }

    protected function fromException(\Throwable $e, array $checks, int $ms, array $secrets): TestResult
    {
        $isTimeout = $e instanceof ConnectionException && str_contains(strtolower($e->getMessage()), 'timed out');
        $category = $isTimeout ? ErrorCategory::TIMEOUT : ErrorCategory::NETWORK_ERROR;
        $checks[] = TestResult::check('network', 'failed', Redactor::clean($e->getMessage(), $secrets, 160));

        return TestResult::make(ErrorCategory::toHealthStatus($category), $checks, $ms, $category, $isTimeout ? 'The provider did not answer in time.' : 'The provider could not be reached.');
    }

    protected function safeBody(Response $response): string
    {
        return mb_substr((string) $response->body(), 0, 300);
    }

    protected function filled(mixed $value): bool
    {
        return $value !== null && $value !== '' && $value !== [];
    }

    protected function coerce(Field $field, mixed $value): mixed
    {
        return match ($field->type) {
            'number' => is_numeric($value) ? $value + 0 : ($field->default ?? 0),
            'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'multiselect' => is_array($value) ? array_values($value) : array_values(array_filter(array_map('trim', explode(',', (string) $value)))),
            default => $value ?? '',
        };
    }

    protected function ms(float $start): int
    {
        return (int) round((microtime(true) - $start) * 1000);
    }
}
