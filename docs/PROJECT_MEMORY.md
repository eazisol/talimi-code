# ZOOM INTEGRATION (owner-approved 2026-12-04, uncommitted)

Development complete for slices A-H: 13th provider `ZoomProvider`, chat video button/card/dialog, real meeting creation, verified webhooks and lifecycle, recording consent and secure sharing, AI meeting summaries with cost tracking, ratings reuse, calendar and reminders (Scheduler NOT started). Local evidence is MOCKED only (Zoom suites 45 pass, e2e zoom-chat 4 pass); live acceptance is an external dependency (Zoom S2S OAuth app, licensed hosts, webhook secret, cloud recording). Setup: `docs/integrations/ZOOM_SETUP.md`. Nothing committed, pushed or deployed. The full regression has not been run yet.

# CURRENT STATUS (authoritative, 2026-12-03) — read this first

Everything below this section is a HISTORICAL record unless it repeats a fact stated here. No credentials are stored in this repo or in these notes.

**Deployed (facts).** Staging runs release `fa1bc54` (frontend https://staging.talimi.co, API https://api-staging.talimi.co). 97 migrations applied (the 5 December-3 ones: subject catalog, AI usage/cost tracking, session materials, subscription cancellation, confirmed commission policy). Queue worker and Reverb run; the Scheduler is intentionally disabled (owner approval). Older "NOT DEPLOYED / fix ready locally" labels in historical rows are obsolete: everything in the release commit is deployed.

**Local release candidate (uncommitted; owner approval needed to commit/push/deploy).** Two fixes: (1) `frontend/src/lib/i18n/admin-content.ts` - the admin commission help text no longer says "existing 15%" (confirmed default is 5%; EN/AR/HE); (2) `backend/app/Http/Controllers/Api/V1/AdminExpensesController.php` - `from`/`to` filters validated as Y-m-d (422), test `AdminExpensesTest::test_malformed_date_filters_are_refused`. No migration, no new environment variable; deploy = frontend build + backend code. Plus docs/trackers/workbook (`docs/Talimi_Project_Status.xlsx`, new sheets "CURRENT 2026-12-03 (all)", "Live results 2026-12-03", "Dec3 live 2026-12-03") and live scripts `e2e/live/s14..s17`, `build-current-status.py`, `reclassify-2026-12-03.mjs`. One worktree only.

**Live acceptance 2026-12-03 (real staging, own QA accounts + the authenticated admin browser session).** Provider lifecycle verified end to end with a QA provider created through registration and approved by the admin (certificate + checklist + plan activation): subjects and missing-subject requests (approve/reject + notifications), availability, booking, accept, complete, summary/recording share/revoke, two-way ratings and prompts, private complaints, USD/ILS payment offers and booking offers, earnings fee_rate 0.05, subscription cancel (plan granted by the admin, no payment), manual suspension, student verification lifecycle, issue reports, forum mentor badge, moderation. Real WebSocket delivery (s05 6/6). EN/AR/HE x desktop/tablet/phone Playwright matrix: 19 student pages and 9 provider pages per cell, all PASS. Results file `audit/remediation/live-acceptance-2026-11-27/results.json`: 2026-12-03 entries PASS/PARTIAL/BLOCKED, 0 FAIL (AI outages are recorded as BLOCKED = EXTERNAL DEPENDENCY, never FAIL).

**Reconciled counts (unique in-scope universe = original 68 in scope + four modules 41 + N-01..N-12 = 120; client QA 126 and meeting 114 OVERLAP and are classified, not added).** LIVE PASS 72 (60.0%), PARTIAL 31, other 17 (external/client/not re-verified). Development complete per the trackers' own labels: 109/120 (90.8%); the other 11 are blocked on external credentials/consent or a client decision (Google consent #4/#39/#41/#60/#61, mailbox #65, Scheduler #68, payment fee rules M2-07, plus #7, #51, #66). Per tracker (live status today): original 70: 42 PASS, 18 PARTIAL, 6 EXTERNAL, 1 not re-verified, 2 out of scope, 1 suites-only (#69); four modules: 21 PASS, 11 PARTIAL, 4 EXTERNAL, 3 not re-verified, 1 blocked, 1 client confirmation, 1 out of scope; N-01..N-12: 9 PASS, 2 PARTIAL, 1 client confirmation; client QA 126: 12 PASS, 5 PARTIAL, 3 external, 43 not individually re-verified, 27 client confirmation, 33 out of approved scope, 3 not re-verified; meeting 114: 18 PASS, 55 PARTIAL, 11 external, 6 not re-verified, 24 deferred/hold (not counted). Integrations 12: Reverb LIVE PASS; Payments safe-disabled; 5 PARTIAL; Gemini external; OpenAI/S3 not configured; WhatsApp/WebXceed not activated. Per-requirement rows: `audit/remediation/live-acceptance-2026-12-03/CURRENT-STATUS-ALL.csv` (columns: id, feature, development, deployed, live status, evidence, remaining work, dependency, responsible) and `current-status-summary.json`. December-2 percentages are NOT current results.

**External dependencies (genuine blockers).** Gemini quota/billing (all AI features, actual AI cost measurement, s11/s12 and AI-dependent rows); SMTP inbox-vs-spam proof (QA mailbox holder); Google consent (OAuth/Calendar/Drive); Zoom credentials (automatic meeting/recording); rotated WhatsApp Green API / WebXceed credentials; admin password in the shell only if the s07 script is wanted (admin checks were done in the authenticated browser session).

**Client/owner actions.** Client: VAT base and FX source; entitlement after cancellation; paid-plan prices/trial; payment gateway and scope; Zoom/Google accounts; 33 new-scope rows. Owner: approve commit/push/deploy of the local fixes; enter official AI rates only from official pricing (prepared in `audit/remediation/live-acceptance-2026-12-02/ai-official-rates-2026-12-03.*`, none entered); Scheduler activation; credential entry in Admin > Integrations.

**QA data left on staging (all authorised, no client data touched).** QA accounts (students/provider, kept outside the repo in `e2e/live/.work`, gitignored); QA provider `user 33` unlisted (plan off); QA subjects "QA Test Subject Dec3" and the approved "QA Missing Subject ..." are hidden (public catalog is exactly 10 categories / 102 subjects); a few QA conversations, bookings (cancelled/completed), offers, complaints (admin-visible) and the dismissed QA complaint/support report. Client Test Provider/Student/Admin accounts were not modified.

**Gotchas.** `lib.mjs` `call()` silently waits out 429s (use raw fetch to prove rate limits); run s10/s16e one language/viewport per process (`LIVE_LANG`, `LIVE_VP`); the deactivation test consumes QA account `d`; weekly allowance is 3 uploads per QA student; e2e scratch DB needs `PlanSeeder` before `node e2e/run-all.mjs --db-source`; a mentor session can only be completed after its start time; background shell jobs lose piped output (run suites in the foreground or read `results.json`).

---

# Talimi — project memory

Durable facts a new session needs. Facts only; no credentials. Status of work lives in
`TALIMI_PROJECT_PROGRESS.md`, the 70-feature tracker in `docs/CLIENT_MEETING_PREPARATION/04-COMPLETE-70-FEATURE-STATUS.md`
and `docs/Talimi_Project_Status.xlsx`.

## Rules in force (from the owner)
- Never mark locally fixed behaviour as live verified. Local pass = "fixed locally"; live = observed on staging after deploy.
- Do not commit, push or deploy without explicit approval. Do not touch CPA, production or server configuration.
- Scheduler stays OFF (no approval to enable). No real payments. Keep credentials out of logs, reports and Git.
- Status rules: #8 AI Summary Generation is Complete only if every acceptance criterion passes; #9 Summary Display,
  #32 Booking & Live Sessions and #33 Reviews stay Partial until their fixes are verified live.
- Staging QA accounts are approved (dedicated Student and Mentor). Proofs/documents must be synthetic and marked QA.

## Architecture in one screen
- `backend/` Laravel 11 API (Sanctum tokens, DB queue/cache, Purify, Reverb broadcasting). `frontend/` React 19 + TanStack Start.
  `e2e/` Playwright (`node e2e/run-all.mjs`, disposable DB copy; `--db-source`, `--only`, `--keep`).
- Role isolation is enforced twice: frontend `lib/role-access.ts` + `RoleGate` (route level) and backend middleware
  `student` / `mentor` / `admin` (routes/api.php). `/community` = student+mentor, `/notifications` = every role.
  A null role is treated as student on the API.
- Reminders: delivered by the scheduler job when it runs AND lazily per user (`ReminderDelivery`) from
  `/notifications`, `/notifications/unread-count` and `/assistant/reminders`, so they arrive with the Scheduler off.
  Dedupe is a row lock in `SendReminderNotificationJob`; snooze re-arms (`sent_at = null`); offset datetimes are stored as UTC.
- A session can only be completed once it has started (422 before). Booking/session times are labelled with a time zone.
- Forgot-password mail never sends inside the request (SMTP timeout + account-enumeration timing): it runs after the response,
  or on the queue when `TALIMI_EMAIL_QUEUE=true`.
- Summary rendering: Purify `summary` profile allows tables/sub/sup; Markdown math is parked before escaping
  (`MarkdownService`) and simplified client-side (`lib/math-text.ts`). PDF footer links use `FRONTEND_URL`.

## Gotchas
- `datetime` + `timeZoneName` in one `Intl` call throws; use explicit fields (planner crash, fixed).
- Playwright e2e: API limit is 60/min per user; specs that make many calls must wait out 429. A fresh migrated sqlite
  also needs `PlanSeeder` and `CollegeSeeder` (plans, colleges) or checkout / sign-up wizard specs fail.
- Delete the shared Vite cache (`%TEMP%/talimi-e2e-vite-cache-runall`) if the dev server logs "file does not exist in optimize deps".
- Specs that complete a session must call `startSessionNow(id)` first (support/sessions-b4-helpers.ts).
- Files in this repo use CRLF; Python/sed rewrites can change line endings — prefer the Edit tool.

## Client meeting 2026-11-25
- Tracker: `docs/requirements/CLIENT_MEETING_2026-11-25.md` (114 IDs, separate from the 70-feature baseline).
- Client flow docs: `docs/requirements/client-flows/B10-*.md` (also under CLIENT_MEETING_PREPARATION, which is gitignored).
- Green API setup: `docs/requirements/GREEN_API_SETUP.md`. Live WhatsApp stays BLOCKED without credentials.
- New migrations dated `2026_11_26_*` (reminders description/calendar, exams, milestones, lecture source_type, Ask AI thread/action, WhatsApp tables) — created only; do not run on the real `database.sqlite`.
- Study UX: student sidebar collapses Summaries/Books/WhatsApp/Study Tools into one `/study` workspace; Ask AI is a persistent panel; profile has Subscription tab; AppShell sidebar collapses to icons.
- Contact Sync and Proposal Missing = Clarification Pending (not invented). Noah/CPA items stay out of Talimi.

## External dependencies still unmet (cannot be closed from the repo)
| Dependency | What is missing |
| --- | --- |
| Reverb (realtime) | Reverb process on 127.0.0.1:8081, IIS ARR/URL Rewrite/WebSocket rules for `/app` + `/apps`, env, Vercel `VITE_REVERB_*` (see `docs/release/REVERB-STAGING-FIX.md`) |
| Google (sign-in, Calendar, Drive) | A Google test account + OAuth consent; stubs are used in e2e only |
| SMTP | Real credentials and a real mailbox to prove delivery; e2e uses the log mailer |
| Payments | Sandbox keys; checkout answers 503 while payments are disabled |
| Scheduler | Owner approval to enable it; lazy reminder delivery covers the in-app case until then |
| Staging terminal / DB | Needed to deploy, run migrations and read server logs |
| Green API | Instance id/token, webhook secret, authorized test group (`GREEN_API_SETUP.md`) |
| Student/Mentor onboarding field lists | Client must supply exact fields before CM-B6-08/09 |

## Known test drift (specs older than the committed app)
- Google stub specs expect the old `connected=calendar` redirect; the app now uses `/auth/google/complete?code=` + `confirm-link`.
- `flow-recording-ai` "summarisation failure → retry": `ProcessLectureJob` has `$tries=3`, `$backoff=60`, so `queue:work --tries=1`
  leaves the lecture `queued` instead of `failed`.
- `flow-permissions` route sweep flags Google routes that answer 503 when Google is not configured.

## Status snapshot (2026-11-26)
- Original 70-feature baseline (audit/remediation/feature-status-2026-11-11.csv): 44 Complete / 9 Partial / 14 Needs Live Test / 1 Missing / 2 Excluded. Never edit it.
- Re-assessed (audit/remediation/feature-status-2026-11-26.csv, sheet "Status 2026-11-26" in Talimi_Project_Status.xlsx, 04-COMPLETE-70-FEATURE-STATUS.md):
  47 Complete / 11 Partial / 2 Needs Live Test / 7 Blocked / 1 Missing / 2 Out of scope. 47/70 = 67.1% (47/68 in scope = 69.1%).
  Moved to Complete: #8 #12 #13 #25 #49 #59. Moved out of Complete: #9 #32 #33 (Partial until local fixes are live-verified). Blocked: #4 #39 #41 #60 #61 #65 #66.
- Fully live-verified AND deployed: 0. Every fix after commit a768e2d is local, uncommitted and undeployed.
- 25 Nov meeting requirements are tracked separately in docs/requirements/CLIENT_MEETING_2026-11-25.md (114 IDs; never merged into the 70 baseline).
- No clean full e2e result exists for the final tree (the last run was killed part-way). Targeted re-runs and backend 1067/1067 + tsc are the evidence.

## Integration Management (2026-11-26, local only: not committed, not deployed, not live-verified)

- Single source of truth for third-party credentials/settings: Admin > Integrations (`/admin/integrations`),
  registry-driven (`backend/app/Integrations`, registration list `IntegrationServiceProvider::PROVIDERS`).
  Docs: `docs/requirements/ADMIN_INTEGRATION_MANAGEMENT.md`, `docs/integrations/*`. Tracker:
  `audit/remediation/integration-management-tracker-2026-11-26.csv` (separate enhancement; not part of the 70 or
  the 114; overlaps are mapped, not counted twice).
- **Permanent rule** (also in AGENTS.md): every new third-party integration registers in the registry and is managed
  there; no separate credential stores, no hard-coded keys, no integration-specific settings pages.
- Design facts: business code still reads `config('services.*')`; `IntegrationSettingsService` fills it from the
  ACTIVE encrypted version (boot, every queue job, worker loop). Disabled/cleared credentials never fall back to
  `.env`. Secrets: AES-256-GCM, dedicated `INTEGRATIONS_ENCRYPTION_KEYS` (server env only), masked, write-only.
  Permissions `integrations.*` are granted only by `php artisan integrations:grant-permission`; the owner is
  `ADMIN_SEED_EMAIL`. Credential changes need a password re-confirmation (no MFA in the app).
- Facts found while building it: `apiRequest` unwraps a top-level `data` key (the integrations client uses its own
  transport); the framework's default `throttleApi('60,1')` is shared by all routes of a user (the admin authorization
  matrix test now flushes the cache per route); `Route` caches controller instances per route inside one test process.
- Needs before it is live: deploy + migrations `2026_11_27_000001/2`, `INTEGRATIONS_ENCRYPTION_KEYS/CURRENT` on the
  server, `integrations:import-env --apply`, then per-provider live tests (see the deployment guide). Scheduler stays off.
- Honest limits: AWS S3 is access-check only (no storage code path, SDK not installed); payments disabled; WebXceed key
  is only proven by a test email; Google Calendar/Drive need an authorized account; MySQL was not available locally.

## WhatsApp module (2026-11-27, local only: not committed, not deployed, not live-verified)

- Built: admin page `/admin/whatsapp` (overview, groups approve/reject/sync, authorized members, course mapping, files with
  retry, summary runs with retry, audit) and the student view (`/whatsapp-summaries` and the Study workspace tab: approved
  groups, date range up to 30 days, summary history with polling, error/retry, signed attachment downloads). All sample/mock
  cards and `whatsapp-sample.ts` were removed. Credentials and the on/off switch live only in Admin > Integrations
  (`whatsapp_green_api`).
- Facts: Green API does NOT sign webhooks; `webhookUrlToken` arrives as `Authorization: Bearer <token>` (the old HMAC code was
  wrong). History is capped at 1000 messages per chat. Access is explicit admin-granted membership only (no phone matching;
  CM-B9-07 awaits a client decision). The AI sees an anonymised "Member N" transcript; message text is never shown to admins.
  Summaries go through the normal lecture pipeline (`source=whatsapp`).
- Migration `2026_11_27_000003` adds members, summary runs and sync-state columns. Full inventory: `docs/release/FINAL-RELEASE-READINESS-2026-11-27.md`.
- Still needs: Green API credentials, QR-authorised number, an authorised test group, public HTTPS webhook URL + token, then live checks.
- Trackers: one authoritative 114-ID list in `docs/requirements/CLIENT_MEETING_2026-11-25.md` (+ CSV
  `audit/remediation/meeting-114-tracker-2026-11-27.csv`); `docs/CLIENT_MEETING_2026-11-25.md` and the B10-04 report are
  superseded snapshots. 70-feature reassessment: `audit/remediation/feature-status-2026-11-27.csv` (historical baseline unchanged).

## Final regression and release readiness (2026-11-27, local only)

- Verified locally: backend 1213/1213, tsc clean, eslint 0 errors, vite build OK, 77 migrations (63 tracked + 14 new) fresh and upgrade on SQLite.
  Full Playwright first run 609 pass / 77 fail / 9 skip; all 77 classified in `audit/remediation/e2e-regression-triage-2026-11-27.md`
  (7 app bug, 18 Google link flow, 39 outdated test, 10 test-data/harness, 3 environment); affected specs re-run green (57/0 last). MySQL not run.
- Facts learned: Ask AI is a side panel (not a dialog); the sidebar has one "Study" entry; signed-in users are redirected from /login;
  the app reads Google scopes from the TOKEN response, so stubs must return them; React StrictMode runs effects twice in dev (confirm one-time codes once);
  a provider 5xx keeps a lecture queued (transient outage), only deterministic errors end Failed; two e2e runs must never share the artifacts folder.
- Trackers: authoritative 114-ID list is `docs/requirements/CLIENT_MEETING_2026-11-25.md` (102 / 5 / 0 / 7); 70-feature reassessment `feature-status-2026-11-27.csv`
  (47 / 12 / 2 / 7 / 0 / 2); release plan `docs/release/FINAL-RELEASE-READINESS-2026-11-27.md`. Nothing is committed, deployed or live verified.
- Known test drift section above is now resolved except: Google stub drift fixed, flow-permissions fixed, flow-recording-ai retry fixed.

## Client-approved decisions 2026-11-27 (implemented locally, not deployed)
- Deactivation only (no erasure); client-side beautify; free plan 3 lectures/week + 120 min (weekly slots in `lecture_quota_slots`, atomic reservation); students may message any eligible provider; provider booking/payment offers in chat (`chat_offers`, never real payments); Drive import on by default; WhatsApp phone matching (verified phones, approved groups, manual review); domain via `FRONTEND_URL` (prod www.talimi.co, staging staging.talimi.co); real brand assets in `frontend/public/brand`.
- Uploading the same audio file within 2 minutes returns the existing lecture (double-click guard): tests that upload twice must use different audio.
- E2E source DB must have all migrations applied (use a disposable copy + `migrate`); `run-all` does not migrate.
- 70-feature status after decisions: `audit/remediation/feature-status-2026-11-27-decisions.csv` (51/8/7/2/2). Messaging offers tracker: `docs/release/MESSAGING-OFFERS-TRACKER-2026-11-27.csv`. Email runbook: `docs/release/EMAIL-VERIFICATION-RUNBOOK.md`.
- Final QA 2026-11-27: backend 1276/1276; Playwright one uninterrupted run 741 pass / 7 fail / 1 skip (fixed + re-run green); tsc, eslint (0 errors), vite build OK; migrations 82 (63 tracked + 19 new) verified fresh/upgrade/rollback on SQLite, MySQL not run.
- E2E gotchas learned: seed plans/colleges/chatbot options into the disposable source DB (run-all does not seed or migrate); `php artisan serve` is single-threaded so concurrency is proven in PHPUnit; Free plan counts weekly via `lecture_quota_slots` (use `setUploadsUsed` helper, it fills real slots); forum posts of other specs pollute the community i18n scan (the spec resets them); new plan strings need entries in `lib/i18n/app-extra.ts`.
- Drive import is serialised per (student, file) with a cache lock (`DRIVE_IMPORT_IN_PROGRESS` 409); a non-date offer slot is a 422.
- Final counts: 70 features = 51 Complete (local) / 8 Partial / 7 Blocked / 2 Needs Live Test / 2 Out of scope; 114 meeting IDs = 103 / 5 / 3 Blocked / 3 Clarification Pending. List of the 17 incomplete features: FINAL-70-FEATURE-REPORT-2026-11-27.md.
- Release prep 2026-11-27: see docs/release/STAGING-RELEASE-PLAN-2026-11-27.md. Key facts: frontend/vercel.json has staging auto-deploy ON (commit 95d6c23 is on origin/staging) - merge a vercel.json-only commit first; never run migrate:rollback --step=19 (use the L0-L3 ladder; `--step=N` counts migrations); run summaries:privatize-images last; deactivated users must be mapped to suspended before an old-code rollback; do not use Install-BackgroundServices -Enable (starts the Scheduler); MySQL verification scripts: deploy/scripts/mysql-verify.sh and mysql-concurrency.mjs (not yet run).
- MySQL 8.4.13 verification DONE 2026-11-27 (Docker, disposable): mysql-verify.sh 21/21, mysql-concurrency.mjs 4/4 (8 processes), full backend suite 1276/1276 on MySQL. Fixes: migration 2026_11_27_100001 down() (FK index, idempotent), LectureIntake transaction retries deadlocks (3 attempts), test-side JSON order + integration baseline reset. Scripts accept MYSQL_DOCKER=<container>. Report: audit/remediation/mysql-verification-2026-11-27.md.
- Security gate re-check 2026-11-27 (read-only): the GitHub repo is PUBLIC (gate assumed private); no ruleset/branch protection; env `staging` has no reviewers; Vercel secrets are repo-level; a real WebXceed key is in the first commit (rotate); Vercel Git integration for staging is LIVE and makes `Dependency audit` fail (security-regression.mjs) - C0 (`frontend/vercel.json` staging:false) is prepared in the working tree, uncommitted, local gate 111/111. Plan: docs/release/SECURITY-GATE-RESOLUTION-2026-11-27.md (batches A-F). Verdict still NO-GO.
- LIVE acceptance 2026-11-30 on staging (backend e3a071c, frontend built 27 Nov 17:43 PKT): harness `e2e/live/` (s01-s11, build-matrix.py), results in `audit/remediation/live-acceptance-2026-11-27/` (master-matrix.csv 223 rows, results.json, screens/). Live counts: original 70 -> 24 PASS / 27 PARTIAL / 0 FAIL / 14 BLOCKED / 3 NOT TESTED / 2 OUT OF SCOPE; meeting 114 -> 38 PASS / 36 PARTIAL / 2 FAIL / 25 BLOCKED / 13 NOT TESTED. QA accounts + password live only in the gitignored `e2e/live/.work/qa-accounts.json`; admin/provider scenarios run with `LIVE_ADMIN_EMAIL`/`LIVE_ADMIN_PASSWORD` via `node e2e/live/s07-admin.mjs` (not yet run).
- Live bugs: LB-01 Free plan highlights still "3 recordings / month" (data step), LB-02 Ask AI slow / HTML 500 (FIXED LOCALLY: GeminiService interactive timeout 50 s, env GEMINI_INTERACTIVE_TIMEOUT, test GeminiInteractiveTimeoutTest; needs deployment), LB-03 Drive disabled (server env fixed, verified), LB-04 deployed frontend has no Reverb config (redeploy needed; server WSS 101 OK, channel auth OK).
- Weekly allowance renewal was OBSERVED live (QA student 3/3 on 27 Nov showed 0/3 on 30 Nov, period_start Sunday 29 Nov Asia/Jerusalem). Free-plan boundary is a proposal. Scheduler-dependent flows: due reminders (every minute), lectures:recover-stalled (5 min), lectures:prune-uploads (hourly), calendar:sync (15 min).
- Test-harness lesson: parallel suites must merge results.json on write (fixed in lib.mjs); an account's UI language is changed by the API tests, so UI suites must reset locale first; Ask AI on staging needs 5-110 s.
- Owner re-enabled Vercel Git deployments for staging (commit 97601e2): security-regression fails (1) and `Dependency audit` is red; recorded, not bypassed. Exposed WebXceed key still to be revoked; do not import/activate it.
- 2026-11-30 local development (uncommitted): student_ratings, platform_feedback, assistant_suggestion_feedback tables; CommissionCalculator; AssistantInsights; LB-04 root cause = pusher enabledTransports ["wss"] -> failed (fixed to ["ws","wss"], local). Windows Application Control blocks lightningcss .node, so local vite/build/Playwright are unavailable (security control, not bypassed). See docs/release/DEPLOYMENT-PACKAGE-2026-11-30.md.
- SCOPE LOCK 2026-11-30 (owner, mandatory for Claude Code and Cursor): scope = original 70 (without #64 payments and #70 student levels) + four modules (marketplace, commissions/payment offers calculation only, chat and paid offers, AI personal assistant). On hold: voice, mode switch, dynamic permissions/staff types, Moodle/university mail/Gmail, combined sources, book verification, practice exams, annotations, extra version history, full Drive management, extra legal/privacy modules. 114-task tracker is historical (classification in audit/remediation/scope-lock-2026-11-30/). Rule recorded in AGENTS.md.
- Local-only (uncommitted) in-scope work 2026-11-30: student_ratings, platform_feedback, assistant_suggestion_feedback, commission_settings tables; CommissionCalculator + admin config; AssistantInsights + dashboard card; LB-04 fix. Deployment package: docs/release/DEPLOYMENT-PACKAGE-2026-11-30.md.
- 2026-11-30 later: 5 additive migrations (100000-100400) incl. assistant_recommendation_preferences and nullable mentor_profiles.gender; sensitive matching filters OFF (config/assistant_matching.php). Docker Desktop starts fine (MySQL verify done on a disposable container, removed). Application Control blocker details in docs/release/APPLICATION-CONTROL-RESOLUTION-2026-11-30.md; never bypass.
- WORKFLOW RULE 2026-11-30 (owner, in AGENTS.md): finish all committed development first with short focused tests per module; no repeated full regression/build after small changes; ONE comprehensive A-to-Z regression at the end; then release package for approval and staging live acceptance. The long Playwright run was stopped at spec boundary after 65 of 524 remaining tests (0 failures); logs preserved in audit/remediation/regression-2026-11-30/.
- 2026-11-30 final A-to-Z regression done once (see docs/release/FINAL-RELEASE-READINESS-2026-11-30.md): backend 1311/1311, tsc/eslint clean, build OK, 80/80 Playwright spec files executed, 0 unresolved failures (6 re-run), MySQL upgrade OK. Decision: GO for owner-approved staging deployment; live acceptance still pending. 51 Complete = 47 Complete + 4 Complete (local). e2e lesson: run-all needs a migrated source DB; click-before-hydration races are fixed with toPass retries, never by weakening assertions.
- CLIENT DECISIONS 2026-12-01 (also in AGENTS.md): ratings visible only to authorized providers + admins; feedback author retained for admins only (old records stay authorless); manual complaint/suspension review; paid chat offers = message packages (payments off, counting rule blocked); per-student frequency/off for assistant reminders and recommendations. Client QA items are tracked in audit/remediation/scope-lock-2026-11-30/client-qa-tracker-2026-12-01.csv (125 rows). New migrations 2026_12_01_100000..100200 (chat packages, assistant frequency, admin_audit_logs); total new = 8. The Green API token pasted in chat was NOT used or stored; rotate it.
- INTEGRATION CONFIGURATION CENTER 2026-12-01 (also in AGENTS.md): every integration has a registry `guide` (ProviderGuides.php): credentials, internal/external steps, copyable dynamic URLs (UrlContext tokens from config), generate/reveal of shared secrets behind re-auth + audit, nine-state status (never 'operational' without a passing end_to_end check). Endpoints: POST /admin/integrations/{key}/secrets/{field}/generate|reveal. New migrations 2026_12_01_100300 (users.suspension_reason/suspended_until) and 100400 (contact_messages): 10 new migrations in total. QA fixes of 2026-12-01 (client-qa-tracker): B-01..B-47, T-xx applied locally; see the tracker for evidence per row.
- INTEGRATION FUNCTIONAL TESTING CENTER 2026-12-01 (also in AGENTS.md): FunctionalTestRunner + provider functionalTests()/runFunctional(); POST /admin/integrations/{key}/functional/{test}; browser tests via IntegrationBrowserTestController (Reverb nonce over a real WebSocket, Google consent without linking); MessageCatalog gives AR/HE for all guide/test/status text (X-Talimi-Lang header); e-mail needs a person's inbox confirmation before 'operational'. Migrations: 10 new, unchanged by this work. Editing a pending integration version now accumulates on the pending version (a generated webhook token is no longer lost when credentials are saved afterwards).
- FUNCTIONAL TESTING GAPS CLOSED LOCALLY 2026-12-01: Drive `import_file` (temp copy, real import checks, no study records; proves_end_to_end); WhatsApp `summary_generation` (approved group transcript + AI; readiness alone is not E2E; proves_end_to_end on ACTIVE only); Reverb browser websocket (nonce + ws/wss only; `E2E_REVERB=1` + `dec1-reverb.spec.ts` for real socket frames). Evidence messages prefer flow-specific checks (`drive_import`, `summary_generation`, …). B-30 stays Pending client confirmation; unpaid never in available/lifetime. Exact access leftovers: Google = QA consent (Cloud already configured); Reverb = process + IIS ARR (credentials already set); Green API = rotate chat-exposed token + test group.
- FINAL A-to-Z REGRESSION 2026-12-01 (local only; see `docs/release/FINAL-RELEASE-READINESS-2026-12-01.md` and `audit/remediation/regression-2026-12-01/SUMMARY.txt`): backend 1372/1372; tsc/eslint clean; build OK (dummy Reverb); MySQL +10 migrations PASS; security 111/111 with `vercel.json` staging:false; Playwright full 739/28/1 then affected re-runs cleared all fails. Decision: **GO** for owner-approved staging deploy package; **NO-GO** for calling work accepted/live, production, Scheduler, WhatsApp activation, payments, CPA. Commit groups 1–20. HOLD: 33 QA new-scope rows. E2E lessons reinforced: source DB needs PlanSeeder+CollegeSeeder; shared matrix users hit `throttleApi 60,1` — honour 429/Retry-After in chatty specs; EN ICU plurals must match AR/HE placeholder shape for i18n-parity.
- ADMIN INTEGRATIONS UX 2026-12-02 (local): each provider tab uses summary + quick actions + accordion (`IntegrationPanel`); guides/tests embed without duplicate titles; default-open section follows `status_detail.state`. E2E must open accordion sections before asserting form/history/guide body. SMTP spam note is UI guidance (`mail-spam-note`). Commit group 21 proposed.
- ADMIN INTEGRATIONS UX REVIEW 2026-12-02 (local): content simplified further — essential SchemaForm vs Advanced (`limits`/`infrastructure`/`policy`/`queue`); Setup→Save→Test→Activate strip; technical env names behind `show-technical-names`; SMTP acceptance/inbox/spam never auto-confirmed; purposes shortened with MessageCatalog AR/HE. Evidence: `audit/remediation/integrations-ux-2026-12-02/` (before partial 7, after 12, UX-VERIFICATION.md). E2E fields that moved to Advanced must `openSection(section-advanced)`.
- ADMIN INTEGRATIONS UX RELEASE 2026-12-02: consolidated into **one local commit** (group 21). **Not frontend-only** — backend + frontend; **new migrations: 0**; credentials/configs preserved. Deploy order: backend then frontend. No push/deploy/activation from the agent. See `DEPLOYMENT-PACKAGE` §16 and `STAGING-DEPLOYMENT-PREPARATION` addendum 2026-12-02.
- ADMIN INTEGRATIONS MINIMAL UX 2026-12-02 (local, not pushed): one schema-driven compact panel for all 12 — header (name/icon/purpose/status/enable + next action only when needed); essential form (2-col); copyable provider values; smart Save/Test/Activate; compact functional tests; only three collapsed sections (Need help / Advanced / Activity & history). StatusResolver: admin-disabled ≠ out-of-scope; `configuredNotTested` when pending_configuration without a pending version. SMTP spam ≠ inbox confirmed. E2E: form is always visible (`section-setup-talimi`); history under `section-activity`. Evidence: `audit/remediation/integrations-ux-2026-12-02/after/`. Keep local until owner visual approval.
- INTEGRATION CONSOLE LABELS 2026-12-02: guide external blocks may set `console_label` (purpose-specific, non-technical); UI uses that instead of generic “Open provider console”; MessageCatalog AR/HE; CompactCopyValues and SetupHelp dedupe identical destination URLs. Official `console_url` values unchanged.
- FINAL INTEGRATIONS UX RELEASE 2026-12-02: owner-approved local commit group 21 consolidates compact Admin Integrations UX + console labels. Deploy **backend then frontend**; **0** new migrations; **0** new env/Vercel vars; credentials preserved; no activation. Owner pushes/deploys manually. See `DEPLOYMENT-PACKAGE` §16 and staging prep addendum 2026-12-02.

## 2026-12-02 live acceptance findings
- Slow/queued lectures were caused by Gemini overload (HTTP 503 on all configured models) and a provider daily-quota 429 (`AI_QUOTA_EXHAUSTED`), not by the queue worker. The app retries (5 min, max 6) and shows honest messages. Do not raise timeouts or clear the queue for this.
- Contact-form e-mail is `skipped` because `TALIMI_CONTACT_TO` is empty and it sends through the (disabled) WebXceed CRM; messages are still stored for Admin. Needs an owner decision (recipient + provider).
- Public DNS for talimi.co has no SPF/DKIM TXT and a DMARC `p=quarantine`: expect spam placement until the owner adds them (no agent DNS changes).
- Release candidate (uncommitted): pricing `$` fix, `LectureRetry` document-lecture fix. Evidence: `audit/remediation/live-acceptance-2026-12-02/`.
- 2026-12-02 browser notes: the extension freezes on native `confirm()` dialogs - run `window.confirm=()=>true` via the javascript tool before delete clicks, only on QA-created records. `window` resize does not change the viewport. Admin account locale is Hebrew, provider account locale Arabic (UI follows the account language on login).
- Reverb guide values: `REVERB_HOST` on the VPS is loopback (publisher); the guide now derives the public host from `app.url` (fix in release candidate).

## 2026-12-03 client decisions (see AGENTS.md section "Client decisions of 2026-12-02/03")
Implemented locally as N-01…N-10 (`audit/remediation/scope-lock-2026-11-30/client-decisions-2026-12-03.csv`). Key engineering facts: AI rates are stored as micros per 1,000,000 units and are effective-dated and EMPTY by design (unknown cost is NULL, never zero); money is integer minor units with a snapshot listing unconfirmed assumptions; session materials are provider-controlled and manual-source only; subscription cancel stops renewal with no refund and provisional access until period end; an admin-saved commission setting overrides the 5 % default. Local browser spec: `e2e/specs/dec3-new-ui.spec.ts` (7 tests). Harness gotcha: `run-all.mjs` does not migrate its scratch DB, so pass `--db-source` of a migrated COPY of `backend/database/database.sqlite`.

## 2026-12-03 release commit (staging branch)
One consolidated release commit holds the 2026-12-02 live-acceptance fixes (pricing `$` note, PDF/text lecture retry, Reverb host in guides, live-suite fixes, trackers/Excel) and the December 3 client requirements N-01…N-12. Deployment is manual by the owner (no push/deploy by Claude). Migrations in order: `2026_12_03_100000_create_subject_catalog`, `2026_12_03_100100_ai_usage_cost_tracking`, `2026_12_03_100200_create_session_materials`, `2026_12_03_100300_subscription_cancellation`, `2026_12_03_100400_apply_confirmed_commission_policy`. MySQL 8.4 rehearsal passed on synthetic data (`audit/remediation/live-acceptance-2026-12-02/mysql-8.4-migration-rehearsal-2026-12-03.md`). Gotchas: the Bash tool collapses doubled backslashes in heredoc Python (use `chr(92)` for PHP namespaces in e2e `phpEval` strings); `docs/TALIMI_PROJECT_PROGRESS.md` mixes encodings (a cp1252 byte exists), so append with shell `cat >>`, never read/rewrite it with Python utf-8; the Docker image `mysql:8.4` was pulled for the rehearsal and may still be on the machine.

## 2026-12-03 live acceptance rounds
Staging runs release fa1bc54. Two local, uncommitted fixes await owner approval: (1) Admin commission help text said "existing 15%" (now the client-confirmed 5% default, EN/AR/HE, `frontend/src/lib/i18n/admin-content.ts`); (2) Admin Expenses `from`/`to` filters are validated as Y-m-d (`AdminExpensesController::filtered`, test `test_malformed_date_filters_are_refused`). The 8 earlier local e2e failures were an e2e scratch DB with 0 plan rows (seed PlanSeeder into the migrated copy before `node e2e/run-all.mjs --db-source`). Live-suite gotchas: lib.mjs `call` silently waits out 429s (use raw fetch to prove rate limits); s10 must be run one language/viewport cell per process (LIVE_LANG, LIVE_VP); the deactivation test consumes QA account `d`; the browser extension shares one localStorage session per profile (admin now; a provider session needs a second browser profile or a re-login). Provider-side Dec 3 flows are the main untested live area. Tracker: `audit/remediation/live-acceptance-2026-12-02/dec3-live-acceptance-2026-12-03.csv`.
