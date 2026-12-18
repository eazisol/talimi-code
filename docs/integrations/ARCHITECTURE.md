# Integration Management: architecture

## Components

| Piece | Location | Role |
|---|---|---|
| Provider contract | `app/Integrations/Contracts/IntegrationProvider.php` | what every integration must implement |
| Abstract provider | `app/Integrations/Providers/AbstractProvider.php` | config mapping, "configured" detection, disabling, test helpers |
| Concrete providers | `app/Integrations/Providers/*Provider.php` | one class per integration (fields, metadata, test, required actions) |
| Registry | `app/Integrations/Registry/IntegrationRegistry.php` | the reviewed list; validates definitions at registration |
| Registration list | `app/Providers/IntegrationServiceProvider.php` (`PROVIDERS`) | the ONLY place a provider is added |
| Field/Result DTOs | `app/Integrations/DTOs/*` | `Field`, `TestResult`, `HealthStatus`, `ErrorCategory` |
| Secrets | `app/Integrations/Security/*` | `SecretCipher`, `SecretMasker`, `Redactor`, `EndpointGuard` (SSRF) |
| Resolver | `app/Integrations/Services/IntegrationSettingsService.php` | effective settings -> Laravel config; revision/refresh |
| Workflow | `IntegrationManager.php` | pending, test, activate, enable/disable, rollback, revoke, import |
| Health / errors / audit | `IntegrationHealthService.php`, `IntegrationErrors.php`, `IntegrationAudit.php` | |
| Access | `IntegrationAccess.php` | `integrations.*` permissions and password re-confirmation |
| API | `app/Http/Controllers/Api/V1/AdminIntegrationController.php` | thin, authorizes every action itself |
| UI | `frontend/src/components/admin/integrations/*`, `routes/admin.integrations.tsx` | generic: no provider-specific component |

## Data model (generic tables, no per-provider table)

* `integration_configs` - one row per (integration, environment): `enabled` (null = not database-managed),
  `active_version_id`, `pending_version_id`, `lock_version` (optimistic concurrency), `source`, `updated_by`.
* `integration_versions` - immutable snapshots: `settings` (non-sensitive JSON), `secrets_encrypted` (hidden from
  serialization), `secret_masks`, `cleared_fields`, `status` (pending/active/superseded/failed/revoked),
  `test_status`/`tested_at` (bound to THIS version), `encryption_key_version`.
* `integration_health`, `integration_test_results`, `integration_errors` (aggregated + counted),
  `integration_audit_logs` (append-only).
* Environment isolation: every row carries `environment` (`INTEGRATIONS_ENVIRONMENT`, default `APP_ENV`), so a
  database copied to another environment never activates its credentials.

## Resolution policy

1. no `integration_configs` row, or a row with no active version and `enabled` null -> **server environment**, nothing applied;
2. database-managed -> ACTIVE version values override the environment (secrets decrypted in memory only);
3. `enabled=false` -> credentials cleared in the running config, **never** the environment value;
4. a secret removed on purpose stays empty; a missing non-secret falls back to its environment value;
5. an undecryptable secret -> integration off + sanitized log (fail secure).

Refresh points: application boot, `Queue::before` (every job), the worker `Looping` event; a cache counter
(`integrations:revision`) makes this one cheap read. Laravel config caching is safe: the overlay writes the
runtime config object after it is loaded, and the module itself uses no `env()` outside `config/`.

## Health and criticality

Health is derived: stored result + current state (disabled, unconfigured, decrypt failure, version changed since
the test, age). Only the *active* AI provider is critical; optional integrations that are unconfigured or disabled
are neutral. The dashboard System Health card reads `GET /admin/stats` -> `system.integrations` (registry
driven) and links each row to `/admin/integrations?tab=<key>`.

## What is intentionally not done

* No generic `.env` editor; `.env` is never written.
* No automatic restart of IIS/Reverb/queue workers.
* No arbitrary URL/endpoint input; endpoints are infrastructure.
* No executable or runtime-registered providers.
* AWS storage is not wired as an application disk.
