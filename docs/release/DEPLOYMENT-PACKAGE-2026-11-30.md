# Deployment package for owner review (staging) — 30 Nov 2026

Nothing here is committed, pushed or deployed. Everything below is local and is **not** live verified until the owner approves a release and the checks in section 5 pass on staging.

## 1. Live-bug fixes

| ID | Fix | Files |
|---|---|---|
| LB-01 | Free plan text: targeted command (touches only the `free` plan `highlights`; prices and quota `features` untouched) | `backend/app/Console/Commands/SyncFreePlanHighlights.php`, `backend/tests/Feature/SyncFreePlanHighlightsTest.php` |
| LB-02 | Ask AI interactive timeout (default 50 s, env `GEMINI_INTERACTIVE_TIMEOUT`) | `backend/app/Services/GeminiService.php`, `backend/config/services.php`, `backend/tests/Feature/GeminiInteractiveTimeoutTest.php` |
| LB-04 | Root cause: `enabledTransports: ["wss"]` under TLS made pusher-js go `initialized -> failed`, so the app never opened a socket. Now `["ws","wss"]`. Verified against staging Reverb with pusher-js in a real browser: `["wss"]` timed out, `["ws","wss"]` connected. | `frontend/src/lib/realtime.ts` (needs a frontend rebuild + deploy) |

LB-01 commands (run on the staging backend, after the code is deployed):

```
php artisan plans:sync-free-highlights --dry-run     # shows Before/After, saves nothing
php artisan plans:sync-free-highlights               # applies; idempotent
# verify: GET /api/v1/plans -> free.highlights[0] == "3 lectures / week"; features.uploads_per_week still 3, max_lecture_minutes still 120
```

## 2. New development in this package (all local)

| Module | Backend | Frontend | Migration |
|---|---|---|---|
| 1. Provider -> student rating (private by default) | `StudentRatingController`, `StudentRating`, `config/ratings.php` | "Rate student" button + dialog on `/mentor/sessions` | `2026_11_30_100000_create_student_ratings_table` |
| 2. Private anonymous feedback + complaints + admin management | `PlatformFeedbackController`, `PlatformFeedback` | `PrivateFeedbackDialog` (student + provider sessions pages), admin tab "Private feedback & complaints" (overview, status, notes, student-rating moderation) | `2026_11_30_100100_create_platform_feedback_table` |
| 4. Configurable commission calculation (percentage or fixed fee; calculation only) | `CommissionCalculator`, `config/commission.php`, `MentorEarningsController` | none yet | none |
| 4b. Commission admin configuration + audit history | `AdminCommissionController`, `CommissionSetting`, `CommissionCalculator::fromConfig` reads the newest admin setting | `CommissionSettingsCard` on Admin > Orders | `2026_11_30_100300_create_commission_settings_table` |
| 6-8. Proactive assistant: objective workload, deterministic study plan, consent-gated break/wellbeing tips, real-provider recommendations, suggestion feedback loop | `AssistantInsights`, `AssistantInsightsController`, routes `GET /assistant/insights`, `POST /assistant/suggestions/feedback` | `AssistantInsightsCard` on the dashboard | `2026_11_30_100200_create_assistant_suggestion_feedback_table` |

Manual suspension already existed (`PUT /admin/users/{id}`); the new admin panel shows complaint pressure but never suspends automatically.

Safe defaults (nothing activates by itself): rating visibility private to provider + admins (`RATINGS_PROVIDER_TO_STUDENT_VISIBLE_TO_STUDENT=false`); commission stays 15 % percentage (`COMMISSION_MODEL`, `COMMISSION_PERCENTAGE_RATE`, `COMMISSION_FIXED_FEE_CENTS`, `COMMISSION_CURRENCY`); wellbeing suggestions still need the existing platform flag `ASSISTANT_WELLBEING_ENABLED` (default off), the student's preference and recorded consent.

## 3. Evidence (local only)

- Backend suite: 1304 passed, 0 failed (full run after all additions); new tests: `StudentRatingTest` 3, `PlatformFeedbackTest` 5, `CommissionCalculatorTest` 4, `AssistantInsightsTest` 8, `SyncFreePlanHighlightsTest` 1. Re-run before release.
- `tsc --noEmit` clean; `eslint src` 0 errors (17 pre-existing warnings; the working tree is CRLF, so run with `endOfLine:auto`).
- Frontend build, Playwright and visual EN/AR/HE + mobile checks of the new UI: **NOT run** (see section 6).

## 4. Release steps (owner approval needed for each)

1. Commit groups and deploy backend (migrations 100000 to 100400 are additive, new tables only; rollback = drop those tables and the nullable `mentor_profiles.gender` column, no existing data touched).
2. Run the LB-01 command. 3. Rebuild/deploy the frontend with `VITE_REVERB_*` set (already set on Vercel).
4. Do **not** enable the Scheduler, payments or WhatsApp as part of this release.

## 5. Staging acceptance after deployment (to be run, then recorded as live evidence)

`node e2e/live/s05-realtime.mjs` (L-WS-1..3 must pass); Ask AI latency; pricing page text EN/AR/HE; provider rating flow; student/provider feedback; admin panel (needs an admin QA login); insights card with consent on/off.

## 6. Blockers

- Windows Application Control blocks `lightningcss.win32-x64-msvc.node` on this machine ("An Application Control policy has blocked this file"), so local `vite`, frontend build and Playwright cannot start. This is a security control and was not bypassed. Needs the owner/IT to allow-list it, or a build on another machine/CI.
- Admin and provider QA logins; Google consent; mailbox; Green API; Scheduler approval; WebXceed key revocation; infrastructure security gate.


## 7. Consolidated staging release procedure (HISTORICAL 2026-11-30: superseded by §10 and §14 — the release is now **10** migrations, rollback is `--step=10`; use `STAGING-DEPLOYMENT-PREPARATION-2026-12-01.md` for the exact commands)

**Contents:** LB-01 command, LB-02 Gemini timeout, LB-04 realtime transport fix, modules M1-06/07/08 (provider->student rating, anonymous feedback, complaint admin), M2-01..06 (commission engine + admin config + audit), M4-06..15 (assistant insights, time management, recommendations, preference collection, feedback loop, opt-out).

**The five additive migrations (exact names, run in this order):**
1. `2026_11_30_100000_create_student_ratings_table`
2. `2026_11_30_100100_create_platform_feedback_table`
3. `2026_11_30_100200_create_assistant_suggestion_feedback_table`
4. `2026_11_30_100300_create_commission_settings_table`
5. `2026_11_30_100400_create_assistant_recommendation_preferences` (also adds nullable `mentor_profiles.gender`)

The previous brief said "four"; the voluntary-preference work added the fifth. All five only create new tables or add one nullable column.

**Before:** verified database backup (as in the 27 Nov release); note the current `git rev-parse --short HEAD` as the rollback target; confirm Scheduler, payments and WhatsApp stay off.
**Deploy:** backend (pull, `composer install --no-dev`, `php artisan migrate --force`, `php artisan config:cache`, restart queue worker and Reverb task); run `php artisan plans:sync-free-highlights --dry-run` then without `--dry-run`; rebuild/deploy the frontend (Reverb variables already set).
**Rollback (data-preserving):** `php artisan migrate:rollback --step=5 --force` (drops only the five new objects; no pre-existing table is touched except removing the nullable `gender` column), redeploy the previous commit, restore the frontend deployment. Do NOT restore the whole database backup unless data corruption is proven, because users keep creating data.
**Verify after deploy:** `node e2e/live/post-deploy`-style checks (`deploy/scripts/post-deploy-verify.mjs`), `node e2e/live/s05-realtime.mjs` (L-WS-1..3), pricing text EN/AR/HE, Ask AI latency, provider rating + feedback + commission card (admin QA login), assistant card with consent on/off, opt-out and erase, and the Section 5 list.

**MySQL evidence (2026-11-30, disposable MySQL 8.4 container, since removed):** fresh `migrate` OK; `migrate:status` shows all five Ran; `migrate:rollback --step=5` OK; re-apply OK; 31 new-feature PHPUnit tests passed with the MySQL connection. Not covered: upgrade of a copy of the real staging data (no staging data copy was used) and multi-process concurrency (no new concurrent write path was added).

**Static checks:** `deploy/scripts/lint-migrations.sh` -> `destructive=false`.

## 8. Frontend build rule (Reverb configuration)

The local `npm run build` used for checking on 2026-11-30 was made with a DUMMY `VITE_REVERB_APP_KEY` and must never be deployed. The staging frontend must be built by the deployment pipeline (Vercel) with the real values already stored in the Vercel project: `VITE_API_BASE_URL=https://api-staging.talimi.co/api/v1`, `VITE_REVERB_APP_KEY` (the staging Reverb app key), `VITE_REVERB_HOST=api-staging.talimi.co`, `VITE_REVERB_PORT=443`, `VITE_REVERB_SCHEME=https`. After deployment verify the served bundle contains those exact values and that a real WebSocket opens (`node e2e/live/s05-realtime.mjs`, L-WS-1..3).

## 9. Test evidence inventory (all local; none is live acceptance)

- Backend full suite 1311/1311 (last full run, before the envelope fix which touched frontend files only).
- tsc clean, eslint 0 errors, `npm run build` OK (dummy Reverb key, check only).
- Playwright: touched-area subset 76/76; admin screens + planner 21/21; auth 2/2 (alone); remaining-specs batch stopped after 65 passed / 0 failed (524 planned); unit-frontend-lib 26/26 including the new LB-04 and envelope regression tests. Logs: `audit/remediation/regression-2026-11-30/`.
- MySQL 8.4: 82-migration baseline + 5 new migrations, data preserved, rollback and re-apply OK (`deploy/scripts/mysql-upgrade-five.sh`).
- The single A-to-Z regression (full backend, full Playwright, tsc, eslint, build, MySQL concurrency, security, EN/AR/HE, mobile) is deliberately deferred to the end of development per the owner's workflow rule.

## 10. Update 2026-12-01 (client decisions and QA P0 fixes) - supersedes the "five migrations" wording

**Now eight additive migrations, in this order:** the five listed in section 7, then
6. `2026_12_01_100000_create_chat_message_packages` (adds nullable `chat_offers.message_quantity`, creates `chat_message_packages`)
7. `2026_12_01_100100_add_frequency_to_assistant_recommendation_preferences` (two nullable columns)
8. `2026_12_01_100200_create_admin_audit_logs_table`

Rollback is now `php artisan migrate:rollback --step=8 --force` (drops only the new tables/columns). MySQL 8.4 evidence (disposable container): 82-migration baseline + marker data -> 8 migrations OK, data preserved, rollback OK, re-apply OK (`deploy/scripts/mysql-upgrade-five.sh`, now covers all eight).

**New optional environment keys (safe defaults):** `CHAT_PACKAGE_COUNTING_RULE` (empty = counting blocked), `CHAT_PACKAGE_PAYMENT_CONFIRMATION_ENABLED=false`. `RATINGS_PROVIDER_TO_STUDENT_VISIBLE_TO_STUDENT` is removed (students never see these ratings).

**What changed in this package since 2026-11-30:** provider->student ratings visible only to authorized providers and admins; feedback keeps the author for admins (legacy rows stay authorless); chat message packages; per-student reminder/recommendation frequency (incl. off); QA fixes C-03 (no listing with both prices 0, sign-up requires a price), C-04 (profession/languages/field mapping), C-07 (admin plan change persisted + audited), C-08 (false claims removed), C-01 (question restored when Ask AI fails).

**WhatsApp / Green API:** credentials were reported received. They were pasted in a chat message, so they were not used, copied or stored by development. Owner steps: (1) rotate the token (it appeared in a chat), (2) enter instance and token in Admin > Integrations > WhatsApp Green API (encrypted), (3) test connection, (4) confirm the authorized test group, then the group sync/summary workflow is verified live. Scheduler and WhatsApp activation stay off until the owner approves.

**Evidence for this update (local):** focused backend run 305/305 (Admin, Mentor, ChatOffer, ChatMessage, Assistant, StudentRating, PlatformFeedback, Commission, ProviderSignup, IntegrationExtensibility, Session, Message); tsc clean and eslint 0 errors on every touched file. No full regression was re-run (owner workflow rule); the final A-to-Z regression runs once before release.


## 11. Addendum 2026-12-01: client QA fixes, integration configuration center (NOT committed, NOT deployed)

- New migrations (additive, 10 in total now): `2026_12_01_100300_add_suspension_details_to_users` (nullable `users.suspension_reason`, `users.suspended_until`),
  `2026_12_01_100400_create_contact_messages_table`. Rollback: `php artisan migrate:rollback --step=10` (verified for the first 8 on MySQL 8.4; re-run
  `deploy/scripts/mysql-upgrade-five.sh`, now covering 10, before deployment).
- New environment key (optional): `TALIMI_CONTACT_TO` (mailbox for public contact-form messages; empty = messages are only stored in Admin > Feedback > Contact messages).
- New backend routes: `POST /api/v1/contact` (public, throttled, honeypot), `GET|PUT /api/v1/admin/contact-messages`, `GET /api/v1/profile/security-log`,
  `POST /api/v1/admin/integrations/{key}/secrets/{field}/generate|reveal` (re-authentication + audit).
- Scheduler: a one-minute `scheduler-heartbeat` task is registered so Admin can show a real Scheduler status. Registering it does NOT start the Scheduler;
  enabling it on the server remains an owner decision.
- WhatsApp (Green API) go-live steps, in order: (1) rotate the token that was pasted in chat; (2) Admin > Integrations > WhatsApp: enter Instance ID and the NEW token;
  (3) press "Generate secure webhook token", save, Test connection; (4) in the Green API console set webhookUrl (copy from the page) and webhookUrlToken (Copy token);
  (5) approve groups, send a message, test again: the status becomes "Connected and operational" only after a message was stored; (6) then activate.
- Not done / needs the owner: live provider verification of any integration, SMTP/CRM mailbox (C-02), Q-01..Q-12 answers, final landing copy.

## 12. Addendum 2026-12-01: functional testing center (NOT committed, NOT deployed)
- No new migration: the total stays at 10 new migrations (92 files). `deploy/scripts/mysql-upgrade-five.sh` covers all 10 (PASS).
- CORS allows the new `X-Talimi-Lang` header (backend/config/cors.php): deploy backend before frontend.
- New routes: `POST /api/v1/admin/integrations/{key}/functional/{test}`, `POST /admin/integrations/reverb/browser/start|report`, `POST /admin/integrations/google_oauth/browser/start`, `GET .../google_oauth/browser/result`.
- The Google authorization test uses the existing redirect URI (`/api/v1/auth/google/callback`); nothing new to register at Google.
- Tests never run automatically; every one is an administrator action. Nothing is activated by deployment.

## 13. Addendum 2026-12-01: functional testing gaps (NOT committed, NOT deployed)
- Google Drive: Admin functional test `import_file` runs the real import checks on a temporary copy and deletes it. No lecture, summary, course or quota row is created. This (not `read_file`) is what can mark Drive operational.
- WhatsApp Green API: Admin functional test `summary_generation` builds an anonymised transcript from an **approved** group and calls the active AI provider. No WhatsApp message is sent; nothing is saved. `summary_readiness` alone never marks the integration operational.
- Laravel Reverb: Admin browser test publishes a one-time nonce on private channel `integration.reverb-test.{adminId}`; success requires the exact nonce over `ws`/`wss` (polling fails). Local harness: `E2E_REVERB=1 node e2e/run-all.mjs --only dec1-reverb`. Staging still needs the Reverb process + IIS ARR (credentials already present — see `REVERB-STAGING-FIX.md`). Do not recreate Reverb app credentials.
- Google OAuth/Calendar/Drive: do **not** create a new Cloud client. Remaining access issue = QA account consent on the existing staging project.
- B-30: Pending/Expected wording awaits client confirmation; unpaid amounts must never appear as received (`available`/`lifetime` stay paid-only).
- WhatsApp go-live correction vs §11: operational requires a passing **summary_generation** on the active configuration (after token rotation + approved test group), not merely a stored webhook message.

## 14. Final A-to-Z regression package (2026-12-01, NOT committed, NOT deployed)
- Readiness report: `docs/release/FINAL-RELEASE-READINESS-2026-12-01.md` (**GO** for owner-approved staging deploy; **NO-GO** for live acceptance / production / Scheduler / WhatsApp / payments).
- Evidence folder: `audit/remediation/regression-2026-12-01/` — see `SUMMARY.txt`.
  - Backend **1372/1372**; tsc clean; eslint 0 errors; build OK (dummy Reverb key only); MySQL 10-migration upgrade/rollback/re-apply **PASS**; security **111/111** (`vercel.json` `staging:false`).
  - Playwright full: **739 pass / 28 fail / 1 skip**; all 28 fixed and affected re-runs green (`playwright-affected-rerun.log`, `playwright-folders-studentday-rerun.log`).
- Migrations to apply on staging: the **10** additive files `2026_11_30_100000`…`100400` and `2026_12_01_100000`…`100400` (92 total). Rollback: `php artisan migrate:rollback --step=10` (verified on disposable MySQL 8.4).
- Frontend deploy must use Vercel env with **real** `VITE_REVERB_*` (never the local dummy-key build). Reverb staging credentials/ARR notes already exist — do **not** recreate app credentials; enable process + IIS ARR only (`REVERB-STAGING-FIX.md`).
- C0: keep `frontend/vercel.json` `deploymentEnabled.staging=false` unless the owner explicitly accepts Git auto-deploy risk.
- Commit groups: `COMMIT-GROUPS-2026-11-30.md` groups **1–20** (group 20 = regression i18n/e2e fixes).
- 33 QA “New scope requiring approval” rows stay HOLD. No Scheduler, WhatsApp activation, payments, CPA or production changes in this package.

## 15. Final owner decisions applied (2026-12-01) — authoritative deployment route
- **Backend route = manual `C:\Talimi-Admin\Deploy-Backend.ps1`** (previously successful procedure) with `-Sha`, `-ReleaseZip` and `-ApprovedMigrationsFile` (the 10 names of §10). The GitHub `Staging Deploy` workflow is **not used** (unverified) and **raw `php artisan migrate` is never a fallback**: the script's gate/backup/maintenance sequence is the only migration path. `MANUAL-RELEASE.md` is historical (63-migration list) and must not be used.
- Exact commands (clean `git archive` package, deterministic zip + SHA-256, approved list, backup, deploy, verification, files-only rollback): `STAGING-DEPLOYMENT-PREPARATION-2026-12-01.md` §6.
- Service state: Queue Worker keeps its existing running state; Reverb and IIS ARR already configured (no change); Scheduler stays Disabled.
- Commits: (1) `frontend/vercel.json` only; (2) consolidated tested release. Before pushing: verify project `createDeployments=disabled`, both `vercel.json` flags false, and that `vercel ls` shows no new deployment after the push. Frontend is deployed manually from a clean clone.
- Repository hygiene: `/audit` blanket ignore removed (sanitized trackers/summaries committable; raw logs, screens, terminal dumps, sqlite and live-acceptance evidence ignored); QA mailbox from `LIVE_QA_MAILBOX` (not hard-coded); 16 scratch scripts ignored. Inventory: `COMMIT-GROUPS-2026-12-01-FILES.csv` (250 files, all mapped, 0 unmapped).

## 16. Admin Integrations UX release (2026-12-02) — additive to the package above
- **Scope (owner-approved):** Admin > Integrations compact professional UX for all 12 providers, plus purpose-specific provider console link labels. No change to save/test/activate/reauth/functional-test business rules; no credential schema change; encrypted configs and versions preserved as-is.
- **Not frontend-only:** deploy **backend then frontend**.
  - **Backend:** StatusResolver next-action copy, ProviderGuides (`console_label` + shortened purposes), MessageCatalog EN→AR/HE, SMTP/WebXceed wording.
  - **Frontend:** compact `IntegrationPanel` / `GuidePanel` / `SchemaForm` / `FunctionalTests`, EN/AR/HE chrome, purpose-specific external links.
- **New migrations required: 0.** Do not add names to the approved-migrations file for this commit. If staging still needs the earlier 10 from §10/§14, apply those under the existing gate — this UX commit alone needs **no** `migrate`.
- **New env / Vercel vars: none.** No integration activation, no WhatsApp/payments/Scheduler/CPA change.
- **Evidence (focused only, no full regression):** `audit/remediation/integrations-ux-2026-12-02/UX-VERIFICATION.md`; results in `TALIMI_PROJECT_PROGRESS.md` (PHPUnit Integration\* 28/28; Playwright `dec1-new-ui` 7/7; `admin-integrations` 9/9; console-label pass on Guide|Translation 13/13 + `dec1-new-ui` 7/7).
- **Commit group:** 21 in `COMMIT-GROUPS-2026-11-30.md` (one consolidated local commit; **owner pushes and deploys manually**).
