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

## Scope lock (mandatory, effective 2026-11-30, set by the project owner)

Applies to every Claude Code and Cursor session. Do not implement anything outside this scope; record it and notify the owner first.

- **Approved scope:** (A) the original 70-point requirements (`Talimi_Project_Status(2).xlsx`, `Talimi_Audit_Report.xlsx`), with #64 Payments/Checkout/Webhooks and #70 Student levels and perks EXCLUDED; (B) four modules of the client's detailed message: 1 Service Marketplace, 2 Platform Commissions and Payments (calculation engine and payment-offer functionality only; no real payment integration or activation until the client confirms scope and gateway), 3 Internal Chat and Paid Offers, 4 AI Personal Assistant (smart secretary).
- **On hold (do not build):** voice secretary / voice-to-task, Student/Provider mode switching, advanced dynamic permissions and staff types, outstanding-student levels and benefits, Moodle / university e-mail / Gmail, combined lecture sources, course-book AI verification, lecturer-style practice exams, handwriting/drawing/PDF annotations, additional summary version history, full Google Drive management beyond the approved import, additional legal/privacy modules, and any other requirement outside the 70 points and the four modules.
- The 114-task meeting tracker is a historical record, not automatic scope. Only rows overlapping the approved scope continue; deferred rows do not count against current completion (see `audit/remediation/scope-lock-2026-11-30/`).
- New out-of-scope requests go into `audit/remediation/scope-lock-2026-11-30/out-of-scope-tracker.csv` and the owner is told before any implementation.
- Keep three separate trackers: original 70; four committed modules (`four-modules-tracker.csv`); out-of-scope/deferred. Preserve existing development; never delete or revert it.
- Student ratings of providers' counterpart (provider->student) stay private until the client confirms visibility. Anonymous feedback identities are never exposed.
- Never bypass operating-system security controls (e.g. Application Control); no commit, push, deployment, Scheduler or payment activation without owner approval.

## Development and testing workflow (mandatory, effective 2026-11-30, set by the project owner)

Applies to every Claude Code and Cursor session, inside the scope lock above.

- Finish all committed development FIRST, module by module (frontend, backend, database, permissions, integrations, UI), instead of repeatedly running long suites.
- After each module run only short focused checks: affected backend tests, relevant frontend checks (tsc/eslint on touched files), critical browser scenarios and the relevant authorization/integration checks. After a bug fix rerun only the affected tests.
- Do NOT rerun the full backend suite, full Playwright regression or full build after every small change.
- Never skip mandatory security or critical module-level tests; never weaken assertions; never mark untested functionality complete.
- Record any external credential, client decision or owner approval as an exact dependency and continue independent work.
- When ALL independently achievable committed development is done, run ONE final A-to-Z regression: full backend suite, full Playwright, tsc, eslint, production build, MySQL migrations and concurrency, security/authorization, mobile/desktop and EN/AR/HE. Then prepare the consolidated release for owner approval; after approved deployment complete the staging live acceptance.
- Preserve historical test evidence (`audit/remediation/regression-2026-11-30/` keeps the 2026-11-30 partial regression logs).

## Confirmed client decisions (2026-12-01; do not ask again)

- Provider->student ratings are visible ONLY to authorized providers (the rating provider, or a provider who has/had a session with that student) and to administrators. Students and the public never see them. Enforced server-side.
- Private feedback is hidden from the other person and the public, but the AUTHOR IS RETAINED for authorized administrators (a change from the earlier fully-anonymous build). Records written before this decision keep no author and must never be reconstructed. The policy is shown before sending.
- Complaints and suspension are reviewed MANUALLY by an admin; never suspend automatically from complaints or ratings.
- Paid chat offers are PACKAGES OF MESSAGES (quantity, price, status, consumption, remaining balance). Real payment stays disabled; a package is `pending_payment` until a confirmed payment; the counting rule (what counts as a message) is unconfirmed and stays blocked (`config/chat_packages.php`).
- The assistant's proactive reminder and recommendation frequency is chosen by each student, including off (daily/weekly/monthly/off).
- Green API credentials were supplied by the client. Never copy them from chat into code, docs, logs or tests: the owner enters them in Admin > Integrations (encrypted); the token that appeared in chat should be treated as exposed and rotated.

## Integration configuration experience (mandatory, 2026-12-01, set by the project owner)

Every integration, existing or future (payments included), MUST ship the full self-service configuration experience in
Admin > Integrations, driven by registry metadata, never by provider-specific UI:

- a `guide` entry (`backend/app/Integrations/Guide/ProviderGuides.php`, or `guide()` on the provider): purpose, exact credential
  names (derived from the real field schema, incl. env names), where to obtain each, required permissions/scopes/API switches,
  internal steps, external steps (console link, official docs link, navigation, exact external setting names and copyable values,
  how to verify) and end-to-end verification steps;
- environment-specific URLs ONLY as `{tokens}` resolved from trusted configuration (`Guide/UrlContext.php`: app.url,
  app.frontend_url, Reverb host, Google redirect). Never type or hard-code a staging/production URL;
- secrets the provider console needs (e.g. the WhatsApp webhook token) are declared `generate` / `shared_secret`: generated
  server-side as a PENDING version, revealed only after password re-authentication, audited, never in normal responses, logs or errors.
  Provider-issued credentials (API tokens, client secrets) can never be revealed;
- the nine-state status (`IntegrationStatusResolver`): not configured, missing credentials, external setup required, pending
  configuration, connection verified, end-to-end pending, operational, failed, disabled, always with the exact next action.
  "Operational" requires a PASSING `end_to_end` check; authentication or an HTTP 200 alone never gets there;
- EN/AR/HE chrome (`lib/i18n/integrations.ts` > `integrationsAdmin.guide`), RTL and phone layouts; focused tests
  (`IntegrationGuideTest`, `e2e/specs/dec1-new-ui.spec.ts`).
No payment gateway is integrated or activated by this framework; the Payments entry only documents what a future provider needs.

## Integration functional testing center (mandatory, 2026-12-01, set by the project owner)

On top of the configuration guide above, every integration MUST declare real functional tests wherever technically possible
(`functionalTests()` / `runFunctional()` on the provider; run by `FunctionalTestRunner`, never by provider-specific UI):
- the test does real work on the ACTIVE or the PENDING configuration (candidate values in memory only) and never activates, rolls back or changes health on its own;
- inputs are validated against the descriptor (types, lengths, allowed options, no header injection, no host/URL input), rate limited per administrator,
  integration and (for e-mail) recipient, capped per day, audited by test id and outcome; the payload and the answer are never stored;
- writes use isolated resources and clean up only what they created (S3 `integration-tests/<random>`, a calendar event with a marker, a temp file);
- browser/interactive tests are judged by the SERVER (one-time nonce through a real WebSocket, a real consent result); a polling fallback or a
  claim from the browser never counts;
- e-mail: provider acceptance is NOT inbox delivery; only a person's confirmation (audited) records inbox delivery;
- "operational" requires passing end-to-end evidence from such a test on the active configuration (`proves_end_to_end`);
- payments only get a sandbox readiness description until an owner-approved gateway exists: no real transaction, refund or payout, ever.
Tests of this center use mocked providers in the suite (`Http::fake`) and are NEVER reported as live verification.

## Client decisions of 2026-12-02/03 (confirmed by the client; implemented under NEW requirement IDs, separate from the original 70)

- Free plan: 3 lectures per week, 120 minutes per lecture, free community access. Paid plan prices/trial/discounts are NOT decided: never invent them.
- Buyer currencies: USD or ILS. VAT 18 %. Platform commission default 5 % (the fixed-fee model stays available but is not the default).
  The buyer pays the payment-processing fee. VAT base (inclusive/exclusive, on commission/processing fee) and the FX source are NOT confirmed:
  money is calculated in integer minor units with stored snapshots, and no FX conversion is assumed.
- Cancelling a subscription stops future renewal; no refund. Entitlement after cancellation is unconfirmed. No gateway is activated.
- Chat packages: the provider sets price and message limit and manually sends a "Request Additional Payment" offer (provider-set amount, optional
  description). There is NO automatic message counting or restriction, and no entitlement without a verified payment.
- Two-way ratings after completed meetings (five-star is provisional). Public aggregate provider ratings; complaints are private (admin only).
  Provider->student ratings stay restricted to authorized providers and admins (earlier confirmed decision wins until the client says otherwise).
- The provider independently controls whether the meeting summary and recording are shared with the student (consent, notification, revocation).
  Real Zoom detection needs Zoom credentials; a manual URL is not "complete". No Zoom recording without authorization.
- AI usage and cost are tracked per request with a cost status (actual/calculated/free_tier/estimated/unknown). Rates are effective-dated; never
  invent or back-fill rates. The Admin Expenses dashboard is admin-only.
- Subject categories are database-driven (10 university groups), searchable, EN/AR/HE, with a missing-subject request -> admin approve/reject -> provider notification flow.

## Zoom integration (owner-approved 2026-12-04, new scope separate from the original 70 and the four modules)

- Zoom is the 13th registered provider (`ZoomProvider`), managed only in Admin > Integrations; real Zoom meetings are created from the Student/Provider chat video button. Setup: `docs/integrations/ZOOM_SETUP.md`; tracker: `audit/remediation/zoom-2026-12-04/zoom-requirements-tracker.csv`.
- Never store or return the host `start_url` (fetch it on demand for the authorised host); the join URL is encrypted and only returned by the authorised join endpoint, never in chat payloads or logs.
- Webhooks must verify `x-zm-signature` (HMAC-SHA256 of `v0:{timestamp}:{raw body}`, 5-minute window, idempotent); never mark an unattended meeting completed.
- No recording without consent; the provider independently controls sharing of recording and summary (revocable). Tests use mocked Zoom (`Http::fake`) and are never reported as live verification.
- No Scheduler activation is part of this scope; the reminder job is registered but the Scheduler stays off until the owner approves.

## Integration field-level status (mandatory, 2026-12-08, set by the project owner)

Every integration, existing or future, MUST show a configuration status beside EVERY configurable field in Admin > Integrations, through the shared
components only (`FieldStatus.tsx`, `SchemaForm.tsx`; server side `IntegrationManager::fieldStatuses()` / `configSummary()`), never provider-specific UI:
- indicators: green check = saved and active; amber check = saved as pending; amber pencil = unsaved edit; red = required value missing; grey = optional, not configured. Always icon + text, never colour alone;
- presence is computed on the SERVER from BOTH the active and the pending version (`field.status`: state, required, active_set, pending_set, change). A saved pending value is never reported as missing ("No value stored" is shown only when neither version holds one);
- secrets stay encrypted, masked and write-only: status carries booleans only, never a value or mask of a pending secret; replacing or removing an existing secret is flagged ("will replace", "removal pending");
- every integration shows the compact summary (`config_summary`: required configured/total, missing, pending changes, unsaved changes, connection) and statuses refresh after save, test, activation, clear and rollback and survive a reload (they come from the server);
- configuration status is NOT verification: saved credentials never mean connected or operational (the nine-state status and an end-to-end test decide that);
- new text goes in `lib/i18n/integrations.ts` for EN/AR/HE; new providers need no UI change, only a correct field schema (`required`, `visibleWhen`); tests: `IntegrationFieldStatusTest`, `e2e/specs/integration-field-status.spec.ts`.

## AI cost accuracy and long-recording transcription (owner decisions 2026-12-08)

- gemini-3.5-transcribe accepts at most 98,304 input tokens per request (about 65 min; documented 1 hour). The staging worker log confirmed HTTP 400 for a 95-minute recording (143,237 tokens). Recordings over 30 minutes are transcribed in persistent chunks (`lecture_transcript_chunks`): default 15 min, hard maximum 30 min, with FFmpeg/FFprobe taken from `config/media.php` (portable install, absolute paths in `backend/.env`, never the global PATH; the owner installs it, see `docs/deployment/FFMPEG_SETUP.md`). A chunk refused for its token size is split in two and never retried unchanged. Finished chunks are never re-sent or re-billed. Without FFmpeg a long recording is refused cleanly (nothing sent, nothing billed).
- The 120-minute free-plan lecture allowance is unchanged. Never raise upload limits or timeouts to work around the model limit.
- Cost rules: thinking tokens are billed at the output rate; token usage is priced per token and the per-minute (audio_second) rate is only the fallback when no token rate applies (never both); missing usage or rate is Unknown, never 0; past records are never re-priced. Label every figure measured / calculated / extrapolated / billed.
- Interactions API usage (`usage.total_*_tokens`) is read tolerantly next to `usageMetadata`; confirm the real field names on staging after deployment.

## Phase separation and status dimensions (owner, 2026-12-09)

- PHASE 1 = all development and local QA (no deployment, no paid or live provider calls); PHASE 2 = owner-approved consolidated staging deployment; PHASE 3 = live verification, real provider integrations and client acceptance.
- Every requirement carries six separate statuses: A development, B local QA, C staging deployment, D live verification, E external dependency, F client decision (`audit/remediation/phase1-2026-12-09/MASTER-STATUS-PHASE1.csv`). Pending deployment, credentials, consent or a live check never lower A; a mocked-provider test never raises D.
- A requirement is development-complete only when functionality, permissions, validation, EN/AR/HE + RTL and local tests are done. An unresolved business rule is never invented: record the exact question in `audit/remediation/phase1-2026-12-09/CLIENT-DECISIONS-OPEN.md` and keep the row not complete.
- Use logical CSS utilities (start/end: `ms-`, `me-`, `ps-`, `pe-`, `border-s`, `rounded-ee-`, `end-0`) instead of physical left/right ones so Arabic/Hebrew layouts mirror correctly; the social image comes from the site's own `/brand/` file (`VITE_SITE_URL` optional), never a third-party host.
- The e2e scratch database must be migrated to the current head and seeded (CollegeSeeder, PlanSeeder); a machine sleep mid-run causes false timeouts: re-run only the affected specs.

## Admin-manageable business rules (permanent standard, owner, 2026-12-10)

Every applicable business rule, plan limit, price, content item, policy and feature preference must be manageable through the Admin Panel by a non-technical administrator. Avoid hard-coding configurable business decisions.
- Register the setting in `backend/app/Settings/SettingsRegistry.php` (group, type, validation, recommended default, `config` path the business code already reads, impact `financial`/`privacy`, `provisional`); it then appears in Admin > Platform Settings (`/admin/settings`) with description, recommended default, saved status, unsaved indication, save/cancel, reset, history, rollback and (for financial/privacy impact) explicit confirmation with an optional effective date.
- Business code reads `config()` only (PlatformSettings applies saved values at boot) and enforces the value server-side; a setting that only changes a label or stores an unused value is not complete.
- Safe recommended defaults, validation, permissions and audit are mandatory; secrets stay in Admin > Integrations. Infrastructure settings are never registered. New settings must not alter past invoices, transactions or agreed prices.
- Client authorisation of 2026-12-10 covers ordinary business defaults only; it does not approve live payment activation, unlimited spending, legal claims, production changes or new scope.

## Stripe payments (owner-approved 2026-12-11; new scope separate from the original 70 and the four modules)

- Stripe is the 14th registered provider (`StripeProvider`), managed only in Admin > Integrations; setup: `docs/integrations/STRIPE_SETUP.md`; tracker: `audit/remediation/stripe-2026-12-11/stripe-requirements-tracker.csv`.
- TEST MODE ONLY. A live key is refused by `StripeApi` and live webhook events are ignored until the owner switches on Platform Settings > "Allow LIVE Stripe payments" (`services.stripe.live_allowed`). Never enable it, never use live keys, never commit or paste keys.
- Amounts come only from `CheckoutCalculator` and are frozen in `orders.pricing_snapshot`; the browser sends ids only. A paid event whose amount or currency differs from the order grants nothing. Webhooks: `Stripe-Signature` (5-minute window), idempotent by event id, state-based handlers.
- Refunds are administrator-only, confirmed, idempotent; cancelling a subscription never refunds. Provider earnings are a ledger only: no Stripe Connect transfer is created (`billing.payouts.enabled` stays off) until the owner decides on eligibility; `ProviderPayoutService` is prepared (refuses everything while off; reserve-then-transfer with one idempotency key, retry-safe). The Stripe migrations are idempotent and `migrate:rollback` is a no-op by design: the rollback is the database backup. Staging package: `docs/release/STAGING-RELEASE-STRIPE-2026-12-11.md`.
- Two separate environments (2026-12-11): Admin > Integrations > Stripe keeps TEST and LIVE credentials apart (`test_*` / `live_*` fields, `active_mode` default test; shared `EnvironmentsPanel`, registry `environments()` metadata, never provider-specific UI). `StripeEnvironment` is the only gate: live needs the owner Platform Setting, saved live credentials, a passed live connection check and a signed live webhook (bound to credential fingerprints); it never falls back to test. Orders, subscriptions, customers, refunds and webhook events keep their own environment and never touch the other. Live stays DISABLED until the owner explicitly authorizes it.
- TLS verification is never disabled; use `INTEGRATIONS_CA_BUNDLE` or `curl.cainfo` for the CA file. Chat offers (`/offers/{id}/pay`) and provider plans (`plans.audience`) are paid through the same Stripe flow; no message counting.
- Tests use mocked Stripe (`Http::fake`) and are never reported as live verification. The Stripe business rules (periods, proration, downgrade timing, session currency, expiry, hold days, invoice prefix) are Platform Settings.

## Client feedback and AI-quality planning (owner, 2026-12-14)

- The client's feedback of 13 Dec 2026 (43 items) is tracked in `docs/qa/CLIENT-FEEDBACK-2026-12-13-TRACKER.csv`. Only defects, translation/RTL fixes and wording are in scope without further approval; enhancements and new scope (student-to-student messaging, usernames, anonymous posts, comment likes, Community sharing, Israeli institutions import, answer-source switch) wait for the owner's go-ahead under the scope lock. Do not treat a client request as approved scope.
- Provider plans are purchasable only by providers (`plans.audience`); public pricing visibility is a separate marketing decision.
- The client's reference study guide is a manually edited and externally researched publication. Never present automated AI output as reviewed or researched; keep AUTOMATED / REVIEWED / RESEARCHED labels apart. No paid AI test calls until the remaining authorised budget (record: USD 5 total, about 1.3 used on 2026-12-08) is reconciled by the owner.
- Never run local transcription/alignment or a headless browser on the shared Talimi/NOA server, and no load test, without the owner's approval and a capacity measurement (`deploy/windows/Measure-Capacity.ps1`, read-only, run by the server administrator).
