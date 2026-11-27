<?php

namespace App\Integrations\Registry;

use App\Integrations\Contracts\IntegrationProvider;
use App\Integrations\Exceptions\IntegrationException;

/**
 * The reviewed list of integrations. Providers are registered in code (see IntegrationServiceProvider);
 * nothing here can be changed at runtime from the Admin UI.
 *
 * Registration rules (violations throw, so a bad definition fails the first request and the test suite):
 *  - the key is unique, lowercase snake_case and immutable;
 *  - every field name is unique inside its provider and a sensitive field is never also readonly;
 *  - a field must not map onto a protected infrastructure variable (APP_KEY, DB_*, ...).
 */
class IntegrationRegistry
{
    /** @var array<string, IntegrationProvider> */
    private array $providers = [];

    public function register(IntegrationProvider $provider): void
    {
        $key = $provider->key();
        if (! preg_match('/^[a-z][a-z0-9_]{1,63}$/', $key)) {
            throw new IntegrationException("Invalid integration key [{$key}].", 'invalid_definition', 500);
        }
        if (isset($this->providers[$key])) {
            throw new IntegrationException("Integration [{$key}] is already registered.", 'duplicate_definition', 500);
        }

        $seen = [];
        $protected = (array) config('integrations.protected_env', []);
        foreach ($provider->fields() as $field) {
            if (isset($seen[$field->name]) || ! preg_match('/^[a-z][a-z0-9_]{0,63}$/', $field->name)) {
                throw new IntegrationException("Integration [{$key}] has an invalid or duplicate field [{$field->name}].", 'invalid_definition', 500);
            }
            $seen[$field->name] = true;
            if ($field->envVar !== null && in_array($field->envVar, $protected, true)) {
                throw new IntegrationException("Integration [{$key}] field [{$field->name}] maps onto protected infrastructure setting [{$field->envVar}].", 'protected_setting', 500);
            }
            if ($field->isSensitive() && ! $field->editable) {
                throw new IntegrationException("Integration [{$key}] field [{$field->name}] is sensitive and must be editable.", 'invalid_definition', 500);
            }
        }

        $this->providers[$key] = $provider;
    }

    public function has(string $key): bool
    {
        return isset($this->providers[$key]);
    }

    public function get(string $key): IntegrationProvider
    {
        return $this->providers[$key] ?? throw new IntegrationException('Unknown integration.', 'unknown_integration', 404);
    }

    /** @return array<string, IntegrationProvider> ordered by the provider's display order */
    public function all(): array
    {
        $providers = $this->providers;
        uasort($providers, fn (IntegrationProvider $a, IntegrationProvider $b) => ($a->meta()['order'] ?? 100) <=> ($b->meta()['order'] ?? 100));

        return $providers;
    }

    /** Used by tests that register a demonstration provider: removes it again. */
    public function forget(string $key): void
    {
        unset($this->providers[$key]);
    }
}
