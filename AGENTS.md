# Agent guidelines — Talimi

Monorepo layout: `frontend/` (React 19 + TanStack Start SSR), `backend/` (Laravel API), `mobile/` (Capacitor),
`e2e/` (Playwright), `docs/`, `audit/`. See [README.md](README.md) and [DEVELOPMENT.md](DEVELOPMENT.md).

- Run frontend commands from `frontend/`, backend commands from `backend/`, browser tests from the repo root.
- Never rewrite pushed Git history (no force pushes, no rebasing/amending/squashing of pushed commits).
- Never commit secrets: `.env`, `.env.local` and `backend/.env` stay local; only `*.example` files are tracked.
- Do not edit historical reports in `audit/`; add new reports under `audit/remediation/`.
- Tests that touch data must use a disposable database copy (`node e2e/run-all.mjs` does this); never write to
  `backend/database/database.sqlite` from tests.
- No real provider calls (AI, Google, payments, email) from tests — use the stubs in `e2e/support/`.
- After EVERY completed task, update `docs/TALIMI_PROJECT_PROGRESS.md` with: Task | Changes | Tests | Status | Blockers | Next.
  Keep it factual and concise; never mark a test as passed without evidence (the command or spec that ran, and its result).
  If a task explicitly prohibits all file changes, give the proposed update in the reply instead of writing it.
  Do not treat new or conflicting scope as approved; record it for client clarification.

## Integrations (mandatory rule)

Whenever ANY new third-party integration is introduced into Talimi, its implementation MUST register in the
centralized Integration Registry and be managed through Admin > Integrations (`/admin/integrations`). See
`docs/integrations/ADD_NEW_INTEGRATION.md` and `docs/requirements/ADMIN_INTEGRATION_MANAGEMENT.md`.

Every new integration includes: a registered provider definition (`backend/app/Integrations/Providers`, listed in
`IntegrationServiceProvider::PROVIDERS`); a configuration schema with sensitive-field classification; encrypted
credential management; the dynamic Admin tab; centralized runtime resolution (business code reads `config()`
only, the resolver fills it); a connection test using `EndpointGuard`; health status; sanitized error reporting;
audit history; enable/disable where appropriate; credential rotation; EN/AR/HE translations; authorization;
automated tests (mocked providers); external setup documentation; and deployment/restart notes.

- Never create a separate credential store, never hard-code an API key, never add an integration-specific Admin
  settings page unless a documented requirement cannot be met by the shared framework.
- Never call `env()` outside `config/` and never read a secret outside the resolver/bootstrap boundary; the
  architectural test `IntegrationExtensibilityTest` fails when application code reads a `services.*` block no
  provider covers.
- Infrastructure-only settings (APP_KEY, DB_*, Redis/queue/session/CORS, deployment tokens, server paths, VITE_*)
  are never editable from the UI: see `config/integrations.php` `protected_env` (the documented exception list).
- A new integration is not "Complete" until management UI, business functionality and live verification are done.
