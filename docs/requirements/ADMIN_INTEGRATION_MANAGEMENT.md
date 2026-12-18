# Admin Integration Management

Status: **implemented locally, not committed, not deployed, not live-verified** (2026-11-26).
Tracked as a separate enhancement in `audit/remediation/integration-management-tracker-2026-11-26.csv`
(it does not change the original 70-feature baseline or the 114-task meeting tracker; overlaps are mapped, not double-counted).

One page, `Admin > Settings > Integrations` (`/admin/integrations`), manages every third-party integration:
credentials, settings, connection tests, health, versions/rollback, errors and audit. The page is generated
from a code-defined **Integration Registry**; adding an integration never needs a new settings page or table.

Companion documents (`docs/integrations/`): `ARCHITECTURE.md`, `ADD_NEW_INTEGRATION.md`,
`SECURITY_AND_ENCRYPTION.md`, `CONFIGURATION_AND_ROTATION.md`, `DEPLOYMENT_GUIDE.md`.

## 1. Architecture (summary)

```
Admin UI (generic)  ->  /api/v1/admin/integrations/*  ->  IntegrationManager (workflow, audit, transactions)
                                                      ->  IntegrationRegistry -> IntegrationProvider classes (code only)
Business code (GeminiService, EmailService, ...) keeps reading config('services.*')
        ^ filled, per request / per queue job / per worker loop, by
IntegrationSettingsService (resolver)  <-  integration_configs / integration_versions (encrypted secrets)
```

* **Registry & providers** - `app/Integrations/*`. A provider declares its fields, metadata, connection test and
  required external actions. Registration rules are enforced in code (unique key, no protected infrastructure
  variable, sensitive fields editable and write-only).
* **Resolver** - `IntegrationSettingsService`. No database record = the server environment is used unchanged.
  A database-managed integration uses its ACTIVE version; disabling or removing a credential is final (never
  falls back to `.env`); an undecryptable secret switches the integration off (fail secure).
* **Freshness** - a revision counter is bumped on every activation/rollback/enable/disable. Web requests refresh
  at boot; queue workers refresh before each job and every loop, so a rotated credential is used without
  restarting the worker. Decrypted secrets live only in process memory: never in a shared cache, never in a
  job payload (jobs carry ids, not credentials).
* **Tables** (generic, additive migrations `2026_11_27_000001/2`): `integration_configs`, `integration_versions`,
  `integration_health`, `integration_test_results`, `integration_errors`, `integration_audit_logs`,
  plus `users.admin_permissions`.

## 2. Registered integrations and status

| Key | Category | Criticality | Enable/disable | Test | Notes |
|---|---|---|---|---|---|
| `ai_settings` | ai | critical | no | readiness (no network) | active provider, per-feature mapping, limits |
| `gemini` | ai | critical when active | no | model listing (no billed call) | |
| `openai` | ai | optional | no | model listing | not a failure while Gemini is active |
| `google_oauth` | authentication | optional | no | token endpoint: `invalid_grant` vs `invalid_client` | shared by Calendar and Drive |
| `google_calendar` | calendar | optional | no | shared client + linked-account counts | no token ever read |
| `google_drive` | storage | optional | yes (import) | shared client + linked-account counts | |
| `smtp` | email | optional | yes | connect + auth (+ test email to the requesting admin) | host must be approved |
| `webxceed` | email | optional | yes | reachability; key only proven by a test email | |
| `reverb` | notifications | optional | no | signed publish; `restart_required` until the server agrees | needs server restart / web rebuild |
| `whatsapp_green_api` | messaging | optional | yes | instance state + webhook evidence | |
| `aws_storage` | storage | optional | no | SigV4 HeadBucket | **partial**: the app does not use S3 yet |
| `payments` | payments | optional | no | none | **disabled / out of scope**, no fields |

Other `services.*` blocks in `config/services.php` (`postmark`, `resend`, `ses`, `slack`) are unused Laravel
boilerplate: not integrations, not registered. An architectural test fails the build if application code starts
reading a new third-party settings block that no provider covers.

## 3. Fields, runtime vs restart

Every field is declared in its provider (`app/Integrations/Providers/*`) with type, validation, sensitivity and
**activation** (`runtime` | `restart` | `rebuild` | `external`).

* **Runtime** (no deployment): everything except below.
* **Restart / rebuild**: Reverb `app_id`, `app_key`, `app_secret` (Reverb server restart; the key also needs
  `VITE_REVERB_APP_KEY` and a web rebuild). Talimi never restarts a service itself.
* **External**: Green API webhook secret (must also be registered in the Green API console); Google client
  changes may require users to reconnect.
* **Read-only infrastructure** shown for context only: provider base URLs, Reverb host/ports, Google redirect URI.

## 4. Environment variable classification (backend/.env.example)

A = safely runtime-editable on the Integrations page, B = editable but needs a coordinated restart/rebuild/external
step, C = read-only infrastructure (never editable here), D = unsupported / awaiting approval.
There is **no generic .env editor**.

| Variable | Class | Note |
|---|---|---|
| `ADMIN_SEED_EMAIL` | C | Protected infrastructure: never editable from the Admin UI |
| `ADMIN_SEED_PASSWORD` | C | Protected infrastructure: never editable from the Admin UI |
| `AI_ASK_REQUIRES_SUMMARY` | A | Editable on the ai_settings tab; applied at runtime |
| `AI_DAILY_INTERACTIVE_CALLS` | A | Editable on the ai_settings tab; applied at runtime |
| `AI_PROVIDER_OUTAGE_MAX_RESCHEDULES` | A | Editable on the ai_settings tab; applied at runtime |
| `API_LIST_MAX_ITEMS` | C | Application behaviour flag (not a third-party integration): server-managed |
| `APP_DEBUG` | C | Protected infrastructure: never editable from the Admin UI |
| `APP_ENV` | C | Protected infrastructure: never editable from the Admin UI |
| `APP_FAKER_LOCALE` | C | Protected infrastructure: never editable from the Admin UI |
| `APP_FALLBACK_LOCALE` | C | Protected infrastructure: never editable from the Admin UI |
| `APP_KEY` | C | Protected infrastructure: never editable from the Admin UI |
| `APP_LOCALE` | C | Protected infrastructure: never editable from the Admin UI |
| `APP_MAINTENANCE_DRIVER` | C | Protected infrastructure: never editable from the Admin UI |
| `APP_MAINTENANCE_STORE` | C | Protected infrastructure: never editable from the Admin UI |
| `APP_NAME` | C | Protected infrastructure: never editable from the Admin UI |
| `APP_URL` | C | Protected infrastructure: never editable from the Admin UI |
| `ASSISTANT_PERSONAL_CONTEXT` | C | Application behaviour flag (not a third-party integration): server-managed |
| `ASSISTANT_WELLBEING_ENABLED` | C | Application behaviour flag (not a third-party integration): server-managed |
| `AWS_ACCESS_KEY_ID` | A | Editable on the aws_storage tab; applied at runtime |
| `AWS_BUCKET` | A | Editable on the aws_storage tab; applied at runtime |
| `AWS_DEFAULT_REGION` | A | Editable on the aws_storage tab; applied at runtime |
| `AWS_SECRET_ACCESS_KEY` | A | Editable on the aws_storage tab; applied at runtime |
| `AWS_USE_PATH_STYLE_ENDPOINT` | C | Provider endpoint / infrastructure wiring: server-managed |
| `BCRYPT_ROUNDS` | C | Protected infrastructure: never editable from the Admin UI |
| `BROADCAST_CONNECTION` | C | Protected infrastructure: never editable from the Admin UI |
| `CACHE_PREFIX` | C | Protected infrastructure: never editable from the Admin UI |
| `CACHE_STORE` | C | Protected infrastructure: never editable from the Admin UI |
| `CORS_ALLOWED_ORIGINS` | C | Protected infrastructure: never editable from the Admin UI |
| `CORS_ALLOWED_ORIGIN_PATTERNS` | C | Protected infrastructure: never editable from the Admin UI |
| `DB_CONNECTION` | C | Protected infrastructure: never editable from the Admin UI |
| `DB_DATABASE` | C | Protected infrastructure: never editable from the Admin UI |
| `DB_HOST` | C | Protected infrastructure: never editable from the Admin UI |
| `DB_PASSWORD` | C | Protected infrastructure: never editable from the Admin UI |
| `DB_PORT` | C | Protected infrastructure: never editable from the Admin UI |
| `DB_QUEUE_RETRY_AFTER` | C | Protected infrastructure: never editable from the Admin UI |
| `DB_USERNAME` | C | Protected infrastructure: never editable from the Admin UI |
| `DRIVE_IMPORT_ENABLED` | A | Enable switch on the google_drive tab; applied at runtime |
| `DRIVE_IMPORT_MAX_BYTES` | A | Editable on the google_drive tab; applied at runtime |
| `DRIVE_IMPORT_MIME_ALLOWLIST` | A | Editable on the google_drive tab; applied at runtime |
| `FILESYSTEM_DISK` | C | Protected infrastructure: never editable from the Admin UI |
| `FRONTEND_URL` | C | Protected infrastructure: never editable from the Admin UI |
| `GEMINI_API_KEY` | A | Editable on the gemini tab; applied at runtime |
| `GEMINI_BASE_URL` | C | Read-only infrastructure shown on the gemini tab |
| `GEMINI_FILE_POLL_ATTEMPTS` | A | Editable on the gemini tab; applied at runtime |
| `GEMINI_FILE_POLL_SECONDS` | A | Editable on the gemini tab; applied at runtime |
| `GEMINI_GENERATE_TIMEOUT` | A | Editable on the gemini tab; applied at runtime |
| `GEMINI_SUMMARY_FALLBACK_MODELS` | A | Editable on the gemini tab; applied at runtime |
| `GEMINI_SUMMARY_MODEL` | A | Editable on the gemini tab; applied at runtime |
| `GEMINI_TRANSCRIBE_ALLOW_GENERAL_FALLBACK` | A | Editable on the gemini tab; applied at runtime |
| `GEMINI_TRANSCRIBE_FALLBACK_MODELS` | A | Editable on the gemini tab; applied at runtime |
| `GEMINI_TRANSCRIBE_MODEL` | A | Editable on the gemini tab; applied at runtime |
| `GOOGLE_CALENDAR_SYNC_BUDGET` | A | Editable on the google_calendar tab; applied at runtime |
| `GOOGLE_CLIENT_ID` | A | Editable on the google_oauth tab; applied at runtime |
| `GOOGLE_CLIENT_SECRET` | A | Editable on the google_oauth tab; applied at runtime |
| `GOOGLE_REDIRECT_URI` | C | Read-only infrastructure shown on the google_oauth tab |
| `GREEN_API_API_URL` | C | Read-only infrastructure shown on the whatsapp_green_api tab |
| `GREEN_API_ID_INSTANCE` | A | Editable on the whatsapp_green_api tab; applied at runtime |
| `GREEN_API_TIMEOUT` | A | Editable on the whatsapp_green_api tab; applied at runtime |
| `GREEN_API_TOKEN` | A | Editable on the whatsapp_green_api tab; applied at runtime |
| `GREEN_API_WEBHOOK_SECRET` | B | Editable on the whatsapp_green_api tab; needs an external change |
| `LECTURE_MAX_UPLOAD_SIZE` | C | Application behaviour flag (not a third-party integration): server-managed |
| `LECTURE_MONTHLY_MINUTES_ENABLED` | C | Application behaviour flag (not a third-party integration): server-managed |
| `LECTURE_REJECT_UNKNOWN_DURATION` | C | Application behaviour flag (not a third-party integration): server-managed |
| `LECTURE_RESCUE_QUEUED_AFTER` | C | Application behaviour flag (not a third-party integration): server-managed |
| `LECTURE_RESCUE_VIA_QUEUE_ONLY` | C | Application behaviour flag (not a third-party integration): server-managed |
| `LECTURE_UPLOAD_CHUNK_SIZE` | C | Application behaviour flag (not a third-party integration): server-managed |
| `LECTURE_UPLOAD_TTL_HOURS` | C | Application behaviour flag (not a third-party integration): server-managed |
| `LOG_CHANNEL` | C | Protected infrastructure: never editable from the Admin UI |
| `LOG_DEPRECATIONS_CHANNEL` | C | Protected infrastructure: never editable from the Admin UI |
| `LOG_LEVEL` | C | Protected infrastructure: never editable from the Admin UI |
| `LOG_STACK` | C | Protected infrastructure: never editable from the Admin UI |
| `MAIL_FROM_ADDRESS` | A | Editable on the smtp tab; applied at runtime |
| `MAIL_FROM_NAME` | A | Editable on the smtp tab; applied at runtime |
| `MAIL_HOST` | A | Editable on the smtp tab; applied at runtime |
| `MAIL_MAILER` | A | Editable on the smtp tab; applied at runtime |
| `MAIL_PASSWORD` | A | Editable on the smtp tab; applied at runtime |
| `MAIL_PORT` | A | Editable on the smtp tab; applied at runtime |
| `MAIL_SCHEME` | A | Editable on the smtp tab; applied at runtime |
| `MAIL_TIMEOUT` | A | Editable on the smtp tab; applied at runtime |
| `MAIL_USERNAME` | A | Editable on the smtp tab; applied at runtime |
| `MEMCACHED_HOST` | C | Protected infrastructure: never editable from the Admin UI |
| `MESSAGING_RESTRICT_NEW_CONVERSATIONS` | C | Application behaviour flag (not a third-party integration): server-managed |
| `OPENAI_API_KEY` | A | Editable on the openai tab; applied at runtime |
| `OPENAI_CHAT_TIMEOUT` | A | Editable on the openai tab; applied at runtime |
| `OPENAI_SUMMARY_MODEL` | A | Editable on the openai tab; applied at runtime |
| `OPENAI_TRANSCRIBE_MAX_FILE_SIZE` | A | Editable on the openai tab; applied at runtime |
| `OPENAI_TRANSCRIBE_MODEL` | A | Editable on the openai tab; applied at runtime |
| `OPENAI_TRANSCRIBE_TIMEOUT` | A | Editable on the openai tab; applied at runtime |
| `PAYMENTS_FAKE` | D | Payments are out of scope: awaiting client approval |
| `PAYMENTS_WEBHOOK_SECRET` | D | Payments are out of scope: awaiting client approval |
| `PHP_CLI_SERVER_WORKERS` | C | Protected infrastructure: never editable from the Admin UI |
| `QUEUE_CONNECTION` | C | Protected infrastructure: never editable from the Admin UI |
| `REDIS_CLIENT` | C | Protected infrastructure: never editable from the Admin UI |
| `REDIS_HOST` | C | Protected infrastructure: never editable from the Admin UI |
| `REDIS_PASSWORD` | C | Protected infrastructure: never editable from the Admin UI |
| `REDIS_PORT` | C | Protected infrastructure: never editable from the Admin UI |
| `REVERB_ALLOWED_ORIGINS` | C | Provider endpoint / infrastructure wiring: server-managed |
| `REVERB_APP_ID` | B | Editable on the reverb tab; needs a restart |
| `REVERB_APP_KEY` | B | Editable on the reverb tab; needs a restart |
| `REVERB_APP_SECRET` | B | Editable on the reverb tab; needs a restart |
| `REVERB_HOST` | C | Read-only infrastructure shown on the reverb tab |
| `REVERB_PORT` | C | Read-only infrastructure shown on the reverb tab |
| `REVERB_PUBLISH_TIMEOUT` | A | Editable on the reverb tab; applied at runtime |
| `REVERB_SCHEME` | C | Read-only infrastructure shown on the reverb tab |
| `REVERB_SERVER_PORT` | C | Read-only infrastructure shown on the reverb tab |
| `SANCTUM_STATEFUL_DOMAINS` | C | Protected infrastructure: never editable from the Admin UI |
| `SESSION_DOMAIN` | C | Protected infrastructure: never editable from the Admin UI |
| `SESSION_DRIVER` | C | Protected infrastructure: never editable from the Admin UI |
| `SESSION_ENCRYPT` | C | Protected infrastructure: never editable from the Admin UI |
| `SESSION_LIFETIME` | C | Protected infrastructure: never editable from the Admin UI |
| `SESSION_PATH` | C | Protected infrastructure: never editable from the Admin UI |
| `SESSION_SECURE_COOKIE` | C | Protected infrastructure: never editable from the Admin UI |
| `SUMMARY_MODEL` | A | Editable on the ai_settings tab; applied at runtime |
| `TALIMI_EMAIL_API_KEY` | A | Editable on the webxceed tab; applied at runtime |
| `TALIMI_EMAIL_ENABLED` | A | Enable switch on the webxceed tab; applied at runtime |
| `TALIMI_EMAIL_ENDPOINT` | C | Read-only infrastructure shown on the webxceed tab |
| `TALIMI_EMAIL_FROM` | A | Editable on the webxceed tab; applied at runtime |
| `TALIMI_EMAIL_FROM_NAME` | A | Editable on the webxceed tab; applied at runtime |
| `TALIMI_EMAIL_QUEUE` | A | Editable on the webxceed tab; applied at runtime |
| `VITE_APP_NAME` | C | Front-end build variable (Vercel): rebuild, never editable here |
| `VITE_REVERB_APP_KEY` | C | Front-end build variable (Vercel): rebuild, never editable here |
| `VITE_REVERB_HOST` | C | Front-end build variable (Vercel): rebuild, never editable here |
| `VITE_REVERB_PORT` | C | Front-end build variable (Vercel): rebuild, never editable here |
| `VITE_REVERB_SCHEME` | C | Front-end build variable (Vercel): rebuild, never editable here |
| `WHATSAPP_INTEGRATION_ENABLED` | A | Enable switch on the whatsapp_green_api tab; applied at runtime |

Not in `.env.example` but part of this module (server environment only): `INTEGRATIONS_ENCRYPTION_KEYS`,
`INTEGRATIONS_ENCRYPTION_CURRENT`, `INTEGRATIONS_ENVIRONMENT`, `INTEGRATIONS_REAUTH_TTL`,
`INTEGRATIONS_TEST_RATE_LIMIT`, `INTEGRATIONS_SMTP_ALLOWED_HOSTS`, `INTEGRATIONS_HEALTH_STALE_MINUTES`,
`INTEGRATIONS_SECRET_RETENTION_DAYS`, `INTEGRATIONS_KEEP_VERSIONS`.

## 5. Security (details in `docs/integrations/SECURITY_AND_ENCRYPTION.md`)

* AES-256-GCM (Laravel `Encrypter`), dedicated key set outside the database and the UI, key versioning and
  `integrations:keys rotate`; ciphertext is bound to `environment:integration:field:version`.
* Secrets are write-only: masked previews (`abcd••••••••••wxyz`, fully masked when short), no reveal action,
  masked/blank input never overwrites, clearing needs confirmation, nothing secret in responses, logs, audit,
  errors, health, test results or queue payloads (covered by tests that scan every table and log line).
* Permissions `integrations.view|configure|test|activate|disable|rollback|audit`: the owner admin
  (`ADMIN_SEED_EMAIL`) has all; others only by a server-side grant (`integrations:grant-permission`); there is no
  UI/API to grant them. Credential-changing calls need a password re-confirmation within 10 minutes (no MFA in the
  app yet; `IntegrationAccess::confirm` is where it plugs in).
* SSRF: provider allowlists, https and declared ports only, no redirects, DNS resolved once and pinned, private /
  link-local / metadata ranges blocked, bounded time and size, tests throttled per admin per integration. No
  field accepts a URL; base URLs are infrastructure-managed.
* Audit log is append-only (model refuses update/delete; no route exists); only field **names** are recorded.

## 6. Workflow

1. Edit fields -> **Save as pending** (new encrypted version; the active configuration is untouched).
2. **Test pending** (the candidate's own credentials; result bound to that exact version).
3. **Activate** (atomic, optimistic `lock_version`; blocked after a failed test; an *unproven* test needs explicit
   approval; a failed test has no override). 4. Caches/revision bumped; health re-evaluated.
5. **Restore** a previous retained version (rollback) or **erase** a version's credentials (revoke).
Retention: superseded versions lose their secrets after `INTEGRATIONS_SECRET_RETENTION_DAYS` (default 90) and
only the newest `INTEGRATIONS_KEEP_VERSIONS` (5) keep them (`php artisan integrations:prune`).

## 7. Existing credential migration

`php artisan integrations:import-env --dry-run` (default) lists field **names and counts only**.
`--apply` encrypts the effective server values into version 1 (`source=imported`), ignores placeholders/empty
values, skips integrations that are already managed, never prints a value and never edits `.env`.
Rollback: restoring is simply deleting the integration's rows or disabling database management by restoring the
previous version; the `.env` values were never removed. See `docs/integrations/DEPLOYMENT_GUIDE.md`.

## 8. Acceptance criteria and local status

| Criterion | Local status |
|---|---|
| All supported integrations registered; tabs/forms generated from the registry | **met** (12 providers; e2e proves a provider unknown to the front end renders) |
| Credentials encrypted, masked, never exposed | **met** (51 backend tests, e2e response/DOM/storage checks) |
| Business services use the central resolver | **met** via the config overlay (existing services unchanged); AI per-feature routing added to `AiService` |
| Runtime updates without redeploy; restart-required clearly shown | **met** (Reverb `restart_required`) |
| Connection tests and health | **met locally with mocked providers**; live provider verification pending |
| Versions, rollback, audit, error reporting | **met** |
| Future provider extensibility proven | **met** (test-only demo provider + architecture contract test) |
| Docs and permanent development rule | **met** (`AGENTS.md`, `PROJECT_MEMORY.md`) |
| Live verification | **not done**: needs approved deployment, migrations, encryption key on the server and real provider credentials |

Not complete / honest limits: AWS S3 is access-check only (no storage code path); WebXceed has no non-sending
credential check; Google Calendar/Drive cannot be verified without an authorized account; Reverb WebSocket
handshake and web-build key can only be verified from a browser; no MFA exists to integrate; payments stay out
of scope; AR/HE help text of future providers falls back to English until translations are added.

## Configuration center (2026-12-01)

Each integration page now has: Overview, Internal configuration (purpose, exact credential names and env variables, where to get them, scopes,
steps), External configuration (console and documentation links, navigation, permissions, copyable values built from application configuration,
verification), Required actions (nine-state status with the exact next action), Connection and end-to-end tests, Configuration history and
Recent errors. See `docs/integrations/CONFIGURATION_GUIDE_STATUS.md` and the rule in `AGENTS.md`.
