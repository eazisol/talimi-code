# Final release readiness — 2026-11-27

**Nothing in this document has been executed.** No commit, push, deploy, migration on a real database, or
server change was made. Everything below was verified **locally** (disposable SQLite databases, stubbed
providers) unless a line says otherwise. Nothing is "live verified".

Standing constraints: no CPA / production / server configuration changes, Scheduler stays disabled, payments
are out of scope, the staging security gate is untouched, no secret appears in any file or log.

## 1. Migration inventory

82 migration files in `backend/database/migrations`: **63 already tracked** (staging schema) + **19 new, untracked** (14 from the earlier 2026-11-26/27 work + 5 for the client decisions of 2026-11-27).
Order is strictly by file name; all 19 new files sort after the newest tracked one (`2026_11_20_100000`).

| # | File | Adds | Depends on |
|---|---|---|---|
| 1 | `2026_11_26_000001_add_description_and_calendar_event_id_to_student_reminders` | 2 nullable columns | `student_reminders` |
| 2 | `2026_11_26_000002_create_student_exams_table` | table | `users` |
| 3 | `2026_11_26_000003_create_student_milestones_table` | table | `users` |
| 4 | `2026_11_26_000011_add_source_type_to_lectures_table` | `source_type`, `document_path`; audio columns nullable | `lectures` |
| 5 | `2026_11_26_000012_add_thread_action_to_summary_ai_questions` | `thread_id`, `action`, `proposal` | `summary_ai_questions` |
| 6 | `2026_11_26_100000_create_whatsapp_groups_table` | table | — |
| 7 | `2026_11_26_100001_create_whatsapp_messages_table` | table | 6 |
| 8 | `2026_11_26_100002_create_whatsapp_attachments_table` | table | 7 |
| 9 | `2026_11_26_100003_create_group_course_approvals_table` | table | 6, `courses` |
| 10 | `2026_11_26_100004_create_whatsapp_audit_log_table` | table | 6 |
| 11 | `2026_11_26_100005_add_source_to_summaries_table` | `source`, `source_ref` | `summaries` |
| 12 | `2026_11_27_000001_create_integration_management_tables` | 6 integration tables | — |
| 13 | `2026_11_27_000002_add_permissions_to_users_table` | `users.admin_permissions` | `users` |
| 14 | `2026_11_27_000003_whatsapp_members_runs_and_sync_state` | `whatsapp_group_members`, `whatsapp_summary_runs`, 3 sync columns | 6 |
| 15 | `2026_11_27_100000_allow_deactivated_user_status` | `users.status` accepts `deactivated` (enum -> string; down maps it back to `suspended`) | `users` |
| 16 | `2026_11_27_100001_create_lecture_quota_slots_and_audio_hash` | `lecture_quota_slots` (UNIQUE user+week+slot), `lectures.audio_sha256` | `users`, `lectures` |
| 17 | `2026_11_27_100002_create_chat_offers` | `chat_offers`, `chat_offer_events` (append-only audit), offer link on messages | conversations, 12-13 |
| 18 | `2026_11_27_100003_add_drive_file_id_to_lectures` | `lectures.drive_file_id` (+ index) | 16 |
| 19 | `2026_11_27_100004_whatsapp_phone_matching` | `users.phone_normalized/phone_verified_at`, `phone_verifications`, `whatsapp_group_participants`, `whatsapp_match_reviews`, member source columns | 6, 14 |

Findings: every file name is unique. Three **tracked, pre-existing** files share a date-and-sequence prefix with a
sibling (`2026_09_10_000001`, `2026_09_16_000001`, `2026_09_17_000001`); names differ after the prefix so ordering is
deterministic and they are not changed (they are already deployed).

Local evidence (SQLite, disposable files only): fresh `migrate:fresh` of all 82 = pass (82 ran, 0 pending); **upgrade** from a
database built with only the 63 tracked migrations (`git archive HEAD`), with seeded legacy users (active and suspended),
course, lecture, conversation and message, then `migrate` of the 19 = pass, every legacy row and the user's phone number
preserved; `migrate:rollback --step=5` = pass (new tables/columns gone, `deactivated` mapped back to `suspended`, legacy data intact) then `migrate`
again = pass. Note: existing users' `phone_normalized` stays empty until their number is verified (verification fills it), which is intended.
**MySQL 8.4.13 (disposable Docker container): fresh 82, upgrade 63 -> 82 with data preserved, rollback of the last 5 and of all 19 new, re-apply, real multi-process concurrency: PASS** after two fixes (see `audit/remediation/mysql-verification-2026-11-27.md`).

## 2. Logical commit groups (dependency order)

Several files carry hunks from more than one group (`routes/api.php`, `AppShell.tsx`, `i18n-app.ts`,
`config/services.php`, `AiService.php`, `docs/*progress*`). Split those with `git add -p`; the groups below
are in the order they must land so each commit builds and its own tests pass.

1. **Existing fixes + client-meeting requirements (B1–B8, B10)**: migrations 1–5 and 11; planner/reminders/exams/
   milestones, profile & subscription, sidebar, study workspace, Ask AI panel, summary editor, document/notes summary,
   i18n (`multilingual-b8`, `study`, `document-summary`, …), summary HTML guard + private image handling
   (`SummaryHtmlGuard`, `SummaryHtml` cast, `PdfService`, `DocumentUploadController`), role isolation, related tests/specs.
2. **Integration Management framework**: migrations 12–13; `backend/app/Integrations/**`, `IntegrationServiceProvider`
   (+ `bootstrap/providers.php`), `AdminIntegrationController`, 5 artisan commands, `AiService::providerFor` wiring,
   `AiErrorResponder`, `AdminController::stats`, `User` cast, `config/integrations.php`; frontend `integrations-*`,
   `admin.integrations.tsx`; `run-all.mjs` key injection; `AGENTS.md` rule; `docs/integrations/**`.
   Depends on group 1 only for shared files; can be committed before it if the shared hunks are split.
3. **WhatsApp module** (depends on 2: the provider tab, `GreenApiProvider`): migrations 6–10 and 14; models, webhook
   controller, `GreenApiClient`, jobs, `WhatsAppSummaryService`, student/admin controllers + routes;
   `WhatsAppStudy`, `WhatsAppAdmin`, `whatsapp-api.ts`, `whatsapp-module.ts` i18n, admin nav entry and route;
   removal of `whatsapp-sample.ts`; `WhatsAppIntegrationTest`, `whatsapp-module.spec.ts`;
   `docs/requirements/GREEN_API_SETUP.md`.
4. **Client-approved decisions 2026-11-27** (depends on 1-3): migrations 15-19; deactivation-only accounts (`UserStatus`, `EnsureUserIsActive`, `ProfileController::deactivate`, `profile.settings.tsx`); weekly free-plan quota (`UploadQuota`, `LectureQuotaSlot`, `LectureIntake`, `PlanSeeder`, `upload-allowance.ts`, dashboard/subscription/record); direct student-provider messaging policy (`MessageController`); booking/payment offers (`ChatOffer*`, `SessionBooking`, `ChatOfferCard`, `ProviderOfferDialogs`, `LiveMessages`); Drive import (`GoogleDriveController`, `DocumentLectureFactory`, `drive.tsx`); WhatsApp phone matching (`WhatsAppMatcher`, `PhoneVerificationService`, `PhoneNumber`, `WhatsAppMatchingController`, `PhoneVerificationCard`); client-side Beautify; brand assets (`frontend/public/brand/**`, `Logo.tsx`, favicons, manifest, PDF icon, `app-icons.tsx`); EN/AR/HE strings; their tests and the `cd-*.spec.ts` specs.
5. **Tests + docs + trackers**: remaining specs/support helpers, `docs/PROJECT_MEMORY.md`, progress log, trackers,
   `audit/remediation/*` new reports, this document. Regenerate `routeTree.gen.ts` last (`npx vite build`).

Do **not** commit: `test-results/`, `frontend/.output`, any `.env`, scratch databases.
Order of operations before any commit: owner approval; `git add -p` per group; run that group's tests.

> **Superseded in detail by `STAGING-RELEASE-PLAN-2026-11-27.md`** (exact sequence, Vercel finding N1, data steps, MySQL procedure, live acceptance). Keep this checklist as the short form.

## 3. Controlled deployment checklist (staging; NOT executed)

Preconditions: owner approval; staging security gate and CPA isolation unchanged; Scheduler remains disabled.

1. **Backup**: full database dump + `storage/app` snapshot; confirm the restore drill (`docs/release/RESTORE-DRILL.md`).
2. **Maintenance window / queue pause**: let the queue drain; note the current commit for rollback.
3. **Deploy backend**, then `php artisan migrate --force` — exactly the 19 files in section 1 (additive, except the `users.status` type change in #15), then `php artisan summaries:privatize-images --apply`. Set `FRONTEND_URL` to the environment's own address first (staging `https://staging.talimi.co`, production `https://www.talimi.co`): it builds the PDF footer and mail links.
4. **Provision keys (server environment only)**: `php artisan integrations:keys generate`; set
   `INTEGRATIONS_ENCRYPTION_KEYS`, `INTEGRATIONS_ENCRYPTION_CURRENT` (keep a sealed offline copy of the key).
5. **Import**: `php artisan integrations:import-env` (dry run, review) then `--apply`.
6. **Privileged admin**: `php artisan integrations:grant-permission <owner email> integrations.*`.
7. **Deploy frontend** build; confirm `/admin/integrations` and `/admin/whatsapp` render.
8. **Restart the queue worker** (PHP code changed; the worker also refreshes integration settings before each job).
9. **API health**: Laravel `/up`, admin dashboard System Health, each Integrations tab "Test active configuration".
10. **WhatsApp stays OFF** until Green API credentials, a test group and the webhook token exist (section 5).
11. **Real browser verification on staging** (record evidence): login, summary create/edit/undo/PDF, Ask AI, planner
    reminder, admin Integrations (save pending → test → activate → rollback), admin WhatsApp page loads in the
    disabled/empty state, student `/whatsapp-summaries` shows the honest "not live" state.
12. **Rollback**: code only, via **Staging Rollback**. **Never run a blind `migrate:rollback --step=19`.** The migrations are additive, so the previous release can keep running on the new schema; the data-preserving ladder (L0 forward fix, L1 code rollback with the `deactivated` -> `suspended` pre-step and the summary-image copy-back, L2 selective `--step=N` of the last N migrations only, L3 verified restore into a scratch database first) is in `STAGING-RELEASE-PLAN-2026-11-27.md` section 8. Note: `--step=N` counts migrations, not batches.

## 4. Required environment variable names

Values are never stored in git. Infrastructure-only variables are not editable from the UI.

* Integration framework: `INTEGRATIONS_ENCRYPTION_KEYS`, `INTEGRATIONS_ENCRYPTION_CURRENT`, optional
  `INTEGRATIONS_ENVIRONMENT`, `INTEGRATIONS_SMTP_ALLOWED_HOSTS`, `ADMIN_SEED_EMAIL` (owner).
* AI: `GEMINI_API_KEY` (+ optional `GEMINI_*`, `OPENAI_API_KEY`, `AI_*` routing).
* Google: `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_REDIRECT_URI`.
* Mail: WebXceed variables or `MAIL_*` (SMTP).
* Realtime: `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET` (+ `VITE_REVERB_*` at build time).
* WhatsApp: `WHATSAPP_INTEGRATION_ENABLED`, `GREEN_API_ID_INSTANCE`, `GREEN_API_TOKEN`, `GREEN_API_WEBHOOK_SECRET`,
  `GREEN_API_API_URL` (infrastructure), `GREEN_API_TIMEOUT`.
* Account closing: none (client decided deactivation only; the earlier `ACCOUNT_DELETION_MODE` switch no longer exists).
* Free plan: `LECTURE_FREE_UPLOADS_PER_WEEK` (3), `LECTURE_WEEK_STARTS_ON` (`sunday`, proposal), `LECTURE_QUOTA_TIMEZONE` (default Asia/Jerusalem).
* Offers / matching / import: `CHAT_OFFER_EXPIRY_DAYS` (7), `WHATSAPP_DEFAULT_COUNTRY_CODE` (972), `DRIVE_IMPORT_ENABLED` (true).
* Unchanged: `APP_KEY`, `DB_*`, queue/session/cache, `FRONTEND_URL`.

## 5. External dependencies (still open)

* Green API: instance id/token, QR authorisation of the platform number, an authorised test group, the public HTTPS
  webhook URL, and `webhookUrlToken` set to the webhook token (Green API sends it as `Authorization: Bearer`).
  Green API returns at most the last 1000 messages per chat: older history is not available.
* Gemini key on the target environment for live summary verification; Google OAuth consent for Calendar/Drive.
* Client inputs still pending: onboarding field lists (CM-B6-08/09), updated dashboard requirements, final landing page, "Contact Sync" and "Proposal Missing" scope, native AR/HE review, Green API credentials + authorised test group, payment gateway and rules, dark-background logo, high-resolution icon art and og:image.
* Real consent by the account holder of the authorised test Google account (Drive/Calendar); mailbox access and SPF/DKIM/DMARC confirmation for the e-mail checks (`docs/release/EMAIL-VERIFICATION-RUNBOOK.md`).
* Scheduler approval (CM-B7-04, stays OFF), payments (out of scope). MySQL on a disposable server is **done** (passed). Security gate: `SECURITY-GATE-RESOLUTION-2026-11-27.md` (Batches A-F).

## 6. Decisions recorded

* **Summary images** are now private: stored on the private disk, referenced by one canonical path, served only
  through short-lived signed URLs the API issues (owner 6 h, share link 1 h). After deploying, run
  `php artisan summaries:privatize-images` (dry run) then `--apply` once to move any images an earlier release put on the public disk.
* **Account deletion (#5)**: the client decided on 2026-11-27 that accounts are only DEACTIVATED (no anonymisation or erasure). Reactivation is by an administrator only.
* **Free plan (#15)**: 3 lectures per week, 120 minutes each, renewing weekly; the week boundary (Sunday 00:00, Asia/Jerusalem) is a proposal. Open policies: failed uploads, carry-over, PDF/text uploads.
* **Messaging (#34)**: students may message any active, approved, listed provider; providers can send Request Booking / Request Payment cards. A payment card never charges or marks anything Paid; no gateway exists.
* **WhatsApp access** is now by verified phone number and approved groups (admin override and revocation kept); see CM-B9-07.
* The WhatsApp AI sees an anonymised "Member N" transcript; message text is never shown on the admin pages.

## 7. Verification evidence (local, 2026-11-27, final tree)

| Check | Result |
|---|---|
| Backend `php artisan test` | **1276 passed, 8217 assertions, 0 failed** (this includes the new modules: AccountDeactivation 7, FreePlanWeeklyQuota 10, DirectMessagingPolicy 4, ChatOffers 11, DriveImport 9, WhatsAppPhoneMatching 15, PdfFooterDomain 3) |
| Security / authorization regression | 93 tests (authorization matrix, account security, AI endpoint authorization, infra headers, payment security, integration extensibility/security) pass; every new/changed route sits behind auth middleware (301 API routes scanned); secret scan of the working tree found only fake test values |
| Frontend `tsc --noEmit` / `eslint` / `vite build` | clean / 0 errors (17 pre-existing react-refresh warnings) / OK |
| Migrations (SQLite, disposable files) | fresh 82 ran, 0 pending; upgrade from the 63 tracked with legacy data preserved; rollback `--step=5` + re-apply OK |
| **Migrations and concurrency on MySQL 8.4.13 (disposable Docker container)** | `mysql-verify.sh` **21/21**: fresh 82, upgrade 63 -> 82 with data preserved, verified backup, rollback of the last 5 and of all 19 new (twice) + re-apply; `mysql-concurrency.mjs` **4/4** with 8 real PHP processes; **full backend suite 1276/1276 on MySQL**. Two MySQL-only defects found and fixed (rollback of migration `2026_11_27_100001`, deadlocks on simultaneous uploads). Report: `audit/remediation/mysql-verification-2026-11-27.md` |
| Playwright, one uninterrupted run on the final tree | **741 passed / 7 failed / 1 skipped, 0 flaky, 165 min** (phases: base 619/4, legacy 61/3, googleb5 27/0, fake 34/0 + 1 skip) |
| The 7 failures | all classified and fixed, none were left unexplained: (1) pricing in Arabic showed the new plan texts in English = **real bug, translations added**; (2)+(3) `/community` ar/he = other specs leave English user posts in the shared DB, the scan now uses one known "E2E" sample post; (4) `sessions-b4` expected student-to-student chat, which the client decision forbids, spec updated; (5)-(7) `b5-ai-failures-quota` EN/AR/HE used a monthly counter and the old monthly text, helper and expectation now follow the weekly allowance |
| Re-runs after the fixes | `b5-account-i18n` + `i18n-all-pages` + `sessions-b4`: 89 / 0; `b5-ai-failures-quota`: 13 / 0 |
| Skipped (1) | `flow-calendar-google` "sync tokens: second sync is incremental" is a documented `test.fixme` (incremental syncToken sync was never built by design). Not a hidden failure |
| Earlier-found real bugs fixed by the new e2e/backend work | booking offer with a non-date slot returned 500 (now 422, regression test added); two simultaneous Drive imports of one file could create two lectures (now serialised by a per-student-and-file lock, test added) |
| Concurrency | the Playwright server (`php artisan serve`) is single-threaded, so browser "parallel" calls run one after another. Races are therefore proved in PHPUnit: weekly-quota last-slot race (competing commit injected between count and insert, UNIQUE key decides), double-booking protection of a slot, Drive duplicate/lock, phone number unique per account, one review per participant/reason. The real multi-process race **was run on MySQL** (see the MySQL row) |
| Not done | any live provider check, deployment; MySQL on the staging host itself, production-size data, real HTTP concurrency through IIS |

Verdict: **ready for owner review of the commit groups and for a controlled staging deployment; not ready to be called
complete or live.** WhatsApp stays disabled until Green API credentials, an authorised group and the webhook token exist.

## 8. Live staging verification (2026-11-30)

Backend `e3a071c` is deployed and verified live. Live acceptance (116 recorded tests: 97 PASS, 12 PARTIAL, 3 FAIL, 4 BLOCKED): original 70 -> 24 PASS / 27 PARTIAL / 0 FAIL / 14 BLOCKED / 3 NOT TESTED / 2 OUT OF SCOPE; meeting 114 -> 38 PASS / 36 PARTIAL / 2 FAIL / 25 BLOCKED / 13 NOT TESTED. Open items before this release can be called accepted: LB-02 (Ask AI timeout fix is local only: deploy `GeminiService.php`, `config/services.php`, optional env `GEMINI_INTERACTIVE_TIMEOUT`), LB-04 (rebuild the frontend with `VITE_REVERB_*`), LB-01 (Free plan highlights data update), all admin/provider/Google/e-mail/WhatsApp scenarios (blocked on credentials, see the final live report section 11), Scheduler approval. The infrastructure security gate is **not** cleared by the deployment; the owner re-enabled Vercel Git deployments (97601e2), which fails `security-regression.mjs` again.
