# Security and encryption

## Encryption at rest

* Algorithm: AES-256-GCM via Laravel's `Encrypter` (authenticated). Master keys are **not** `APP_KEY`.
* Keys: `INTEGRATIONS_ENCRYPTION_KEYS="v1:base64:<32 bytes>[,v2:base64:...]"`, `INTEGRATIONS_ENCRYPTION_CURRENT=v1`,
  stored only in the server environment (never the database, never the Admin UI, never git).
  Generate: `php artisan integrations:keys generate --id=v1` (prints the value once for the administrator).
* Envelope: `"<keyVersion>:<ciphertext>"`; the plaintext carries a context
  `environment:integration:field:version`, verified on decrypt, so a ciphertext cannot be moved to another field,
  version or environment.
* Rotation of the master key: add the new key, set CURRENT, run `php artisan integrations:keys rotate`
  (re-encrypts every retained version), then remove the old key. `integrations:keys status` shows counts per key.
* Fail secure: no usable key -> credentials cannot be stored (HTTP 503, UI explains); an undecryptable stored
  secret -> the integration is switched off and logged by field name only.

## What never contains a secret

API responses (masked preview only), frontend state (typed secrets are cleared right after save), HTML, browser
storage, logs, exception messages, audit rows (field names only), health/test results, aggregated errors
(`Redactor` strips keys, bearer tokens, provider key patterns), queue payloads (jobs carry ids), reports and
exports (`secrets_encrypted` is a hidden model attribute). Tests scan every table and every log line.

## Secret handling rules

* Masked preview `abcd••••••••••wxyz` only for long secrets; short ones are fully masked; no reveal action.
* Secret inputs are always empty; blank or masked input keeps the stored value; clearing needs confirmation and
  never falls back to the environment.
* Unknown or read-only field names are rejected; the schema on the server is authoritative.

## Authorization

* Permissions: `integrations.view|configure|test|activate|disable|rollback|audit`.
* Owner (`ADMIN_SEED_EMAIL`) holds all. Others only through a server-side grant:
  `php artisan integrations:grant-permission admin@example.com integrations.view integrations.test`
  (`--revoke` removes). No UI/API grants permissions, so an admin cannot elevate themselves.
* Students/mentors never reach any route (403). Every controller action authorizes itself.
* Credential changes, activation, disabling and rollback require a password confirmation within
  `INTEGRATIONS_REAUTH_TTL` seconds (default 600); `POST /admin/integrations/reauth` is rate limited.
  MFA is not present in the application; integrate it in `IntegrationAccess::confirm`.
* Responses are `Cache-Control: no-store, private`.

## Network safety (SSRF)

`EndpointGuard`: provider host allowlist (exact or `*.suffix`), https + declared ports only, no userinfo, no
redirects, DNS resolved once and the connection pinned (closes the rebinding gap), loopback/private/link-local/
CGNAT/metadata ranges blocked, bounded timeouts and body size. Narrow infrastructure exceptions (the local Reverb
host, an approved SMTP host) come from server configuration, never from admin input. There is no field that
accepts a URL. Connection tests are throttled per admin per integration (default 6/minute).

## Audit and retention

Append-only `integration_audit_logs` (the model refuses update/delete; no route modifies it). Retired credential
versions are erased by `php artisan integrations:prune` (default 90 days, keep newest 5); test results and errors
are pruned by age; audit rows are not pruned.

## Protected infrastructure (never editable here)

APP_KEY, the integration encryption keys, DB credentials, APP_ENV/APP_DEBUG, Redis/cache/queue, session/Sanctum,
CORS, admin seed credentials, server paths, IIS configuration, deployment tokens, arbitrary environment variables
and front-end build secrets. The list is `config('integrations.protected_env')` and the registry refuses any field
that maps onto it.
