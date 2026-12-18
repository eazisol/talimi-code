<?php

namespace App\Integrations\Contracts;

use App\Integrations\DTOs\Field;
use App\Integrations\DTOs\TestResult;
use App\Integrations\Services\TestContext;

/**
 * A reviewed, code-defined integration. Adding an integration to Talimi means adding one of these classes
 * to the registry (see docs/integrations/ADD_NEW_INTEGRATION.md); the Admin page, forms, encryption,
 * versioning, health and audit then work with no provider-specific UI or table.
 *
 * Providers are code only. There is no way to register one at runtime from the Admin UI.
 */
interface IntegrationProvider
{
    /** Immutable id, lowercase snake_case, e.g. "gemini". Used in URLs, tables and audit rows. */
    public function key(): string;

    /**
     * Safe, non-secret metadata: name, description, category, icon, order, features, criticality
     * (critical|optional), supports_enable, supports_test, documentation, runtime_updates, restart_note,
     * external_setup, schema_version, dependencies, status (supported|disabled|unsupported).
     *
     * @return array<string, mixed>
     */
    public function meta(): array;

    /** @return array<int, Field> */
    public function fields(): array;

    /**
     * Apply effective values to the Laravel configuration so existing services (which read config()) use them.
     *
     * @param  array<string, mixed>  $values  field => value (secrets included, in memory only)
     * @param  bool  $enabled  false forces the integration off AND clears its credentials from the config
     */
    public function apply(array $values, bool $enabled): void;

    /** True when every required field has a value. */
    public function isConfigured(array $values): bool;

    /** Whether the integration is effectively enabled given the server configuration values. */
    public function envEnabled(array $values): bool;

    /** Provider-specific connectivity check. Never throws a secret; returns a TestResult. */
    public function test(TestContext $context): TestResult;

    /**
     * What must happen outside the application for these changed fields to be active.
     *
     * @param  array<int, string>  $changedFields
     * @return array<int, array{type: string, message: string}> type: restart|rebuild|external|reconnect
     */
    public function requiredActions(array $changedFields): array;

    /** Other integrations this one needs (e.g. google_calendar depends on google_oauth). */
    public function dependencies(): array;
}
