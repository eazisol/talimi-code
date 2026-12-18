# Staging release plan — 2026-11-27

Status: **PREPARED, NOT EXECUTED.** Nothing was committed, pushed, deployed, migrated on a real database or changed on any server.
The real database, CPA, production, the Scheduler and payments were not touched. Every command below is for a later, approved run.
Companion files: `FINAL-RELEASE-READINESS-2026-11-27.md` (evidence), `COMMIT-GROUPS-2026-11-27.csv` (every file -> group),
`deploy/scripts/mysql-verify.sh` and `deploy/scripts/mysql-concurrency.mjs` (MySQL procedure, not yet run), `SECURITY-GATE.md`, `RELEASE.md`, `MANUAL-RELEASE.md`.

## 0. Verdict

**NO-GO for deployment today. READY for owner review, for the MySQL verification and for a controlled staging dry run once the security gate is cleared.**

Why no-go (all outside development): the staging security gate is still NO-GO (CPA exposure B9/B4, GitHub protection B1/B2, server set-up B5-B7,
B10; step-by-step resolution in `SECURITY-GATE-RESOLUTION-2026-11-27.md`) and no client-side live acceptance has happened. **MySQL verification is complete and passed** (`audit/remediation/mysql-verification-2026-11-27.md`).

This review found **five new release risks** that were not in the earlier documents (section 5 and 8 give the fix for each):

| # | Finding | Severity | Fix |
|---|---|---|---|
| N1 | **Confirmed live on 2026-11-27 (Vercel commit status on the staging head, Production deployments).** `frontend/vercel.json` has `git.deploymentEnabled.staging = true` (commit `95d6c23`, "Enable staging deployments on Vercel", already on `origin/staging`). `RELEASE.md` still says both are `false`. A plain push to `staging` can therefore release the **frontend** to staging.talimi.co at once, before the backend and its 19 migrations, and without the gate | **High** | Section 6: merge a one-file commit that turns it off first; never push release commits to `staging` before that |
| N2 | The deployer never seeds (`db:seed` is forbidden). Migration #16 already writes `uploads_per_week = 3` and `max_lecture_minutes = 120` into the Free plan row (and the code falls back to the same numbers), but the pricing-page **highlights text** ("3 recordings / month") is not part of any migration | Medium | Section 11, phase 6: one targeted update of the Free row's `highlights` only (not the seeder, which would also overwrite prices) |
| N3 | `summaries:privatize-images --apply` **moves** (deletes the public copy of) existing summary images. After it ran, a code rollback would show broken images | Medium | Run it **last**, after live acceptance; keep the file backup; reverse copy in section 8 |
| N4 | A user with `status = deactivated` makes the **old** code fail to load that user (the old enum has no such value) | Medium | Section 8: map them to `suspended` (id list saved first) **before** switching code back |
| N5 | `Install-BackgroundServices.ps1 -Enable` starts **every** task including the Scheduler; the deployer only runs `queue:restart` when `services.enabled` exists. Live checks of #7 (and offer/lecture notifications) need a worker, but the Scheduler must stay off | Medium | Section 5: enable the Queue-Worker task only, by hand, after approval; a `-QueueOnly` switch is recommended, not built |

Smaller fixes made in this pass (documentation/hints only, no behaviour change): `backend/.env.example` now lists the new variable names and says
Drive import is ON by default (it said OFF); two hints said `integrations:generate-key`, the real command is `integrations:keys generate`
(`IntegrationsImportEnv.php`, `config/integrations.php`).

## 1. Working-tree review

* **156 modified + 170 untracked entries (387 files when untracked folders are expanded)**, branch `staging`, HEAD `74825a0` = `origin/staging` (nothing is ahead or behind).
* Every file is mapped to a commit group in `COMMIT-GROUPS-2026-11-27.csv`: group 1 = 123, group 2 = 69, group 3 = 32, group 4 = 70, group 5 = 92, excluded = 1. **49 files carry hunks of more than one group** and are marked `split-with-git-add-p`.
* Preserved: all 19 new migration files, all new modules (offers, quota, deactivation, Drive, phone matching, brand assets), all 7 new `cd-*.spec.ts` and the older new specs, trackers and reports. Nothing was deleted from the tree by this review.
* **Do not commit:** `test-results/` (stray `.last-run.json`), `e2e/e2e/` and `e2e/artifacts/` (ignored, about 105 MB of run output; safe to delete locally), `backend/.env`, `backend/database/database.sqlite`, any `*.sqlite` scratch file, `frontend/.output`, `.claude/`.
* Assets are not git-ignored (checked): `frontend/public/brand/*`, `favicon.ico`, `site.webmanifest`, `backend/resources/brand/talimi-icon.png` ship in the artifact (`backend.zip` excludes only `.env*`, `storage/*`, `bootstrap/cache/*`, `tests/*`, `public/web.config`, `public/version.json`, sqlite).
* Line endings: several files will show "CRLF will be replaced by LF" warnings. They are harmless; do not run a repository-wide normalisation inside the release commits.

## 2. The 19 new migrations (filenames, order, dependencies)

Strictly ordered by file name; all sort after the newest tracked file (`2026_11_20_100000`). Dependency order was checked: 32 foreign keys across the 19 files,
every referenced table is created by an earlier file or earlier in the same file (the 3 "same-file" cases create the parent first). Fresh `migrate` (82) and upgrade (63 -> 82) passed on SQLite; **MySQL not yet run**.

| # | File | Adds | Needs | Old code on the new schema |
|---|---|---|---|---|
| 1 | `2026_11_26_000001_add_description_and_calendar_event_id_to_student_reminders` | 2 nullable columns | `student_reminders` | ignores them |
| 2 | `2026_11_26_000002_create_student_exams_table` | table | `users` | unused |
| 3 | `2026_11_26_000003_create_student_milestones_table` | table | `users` | unused |
| 4 | `2026_11_26_000011_add_source_type_to_lectures_table` | `source_type`, `document_path`, audio columns nullable | `lectures` | old code assumes audio present: **document lectures made by the new code can fail under old code** |
| 5 | `2026_11_26_000012_add_thread_action_to_summary_ai_questions` | `thread_id`, `action`, `proposal` | `summary_ai_questions` | ignores them |
| 6 | `2026_11_26_100000_create_whatsapp_groups_table` | table | - | unused |
| 7 | `2026_11_26_100001_create_whatsapp_messages_table` | table | 6 | unused |
| 8 | `2026_11_26_100002_create_whatsapp_attachments_table` | table | 7 | unused |
| 9 | `2026_11_26_100003_create_group_course_approvals_table` | table | 6, `courses` | unused |
| 10 | `2026_11_26_100004_create_whatsapp_audit_log_table` | table | 6 | unused |
| 11 | `2026_11_26_100005_add_source_to_summaries_table` | `source`, `source_ref` | `summaries` | ignores them |
| 12 | `2026_11_27_000001_create_integration_management_tables` | 6 integration tables | - | unused |
| 13 | `2026_11_27_000002_add_permissions_to_users_table` | `users.admin_permissions` | `users` | ignores it |
| 14 | `2026_11_27_000003_whatsapp_members_runs_and_sync_state` | `whatsapp_group_members`, `whatsapp_summary_runs`, 3 sync columns | 6 | unused |
| 15 | `2026_11_27_100000_allow_deactivated_user_status` | `users.status` enum -> string (accepts `deactivated`) | `users` | **breaks for users whose status is `deactivated`** (N4) |
| 16 | `2026_11_27_100001_create_lecture_quota_slots_and_audio_hash` | `lecture_quota_slots` (UNIQUE user+week+slot), `lectures.audio_sha256` | `users`, `lectures` | ignores both; Free users get a fresh monthly allowance |
| 17 | `2026_11_27_100002_create_chat_offers` | `chat_offers`, `chat_offer_events`, nullable `conversation_messages.chat_offer_id` | `conversations`, 12 | offer cards appear as plain messages "Booking offer" / "Payment request"; open offers can no longer be answered |
| 18 | `2026_11_27_100003_add_drive_file_id_to_lectures` | `lectures.drive_file_id` + index | 16 | ignores it |
| 19 | `2026_11_27_100004_whatsapp_phone_matching` | `users.phone_normalized/phone_verified_at`, `phone_verifications`, `whatsapp_group_participants`, `whatsapp_match_reviews`, member `source`/`matched_jid` | 6, 14 | ignores them; auto-matched members stay `active` |

Destructive-operation scan (the CI rule in `lint-migrations.sh`) found **no** drop/truncate/delete in any `up()`. The type change in #15 and the nullable change in #4 are the only
non-additive steps; neither loses data. All other tables/columns are additive, so the old release can keep running on the new schema (section 8).

## 3. Environment and secret names (values never in git)

**Backend `.env` on the server** (the deployer never edits `.env`; the server admin does, then `php artisan config:cache`):

* Public address: `FRONTEND_URL` (staging `https://staging.talimi.co`, production `https://www.talimi.co`), `APP_URL`, `CORS_ALLOWED_ORIGINS`, `SANCTUM_STATEFUL_DOMAINS`.
* Integration framework: `INTEGRATIONS_ENCRYPTION_KEYS`, `INTEGRATIONS_ENCRYPTION_CURRENT`, `INTEGRATIONS_ENVIRONMENT`, `INTEGRATIONS_SMTP_ALLOWED_HOSTS`, `ADMIN_SEED_EMAIL` (owner), optional `INTEGRATIONS_REAUTH_TTL`, `INTEGRATIONS_TEST_RATE_LIMIT`, `INTEGRATIONS_HEALTH_STALE_MINUTES`, `INTEGRATIONS_KEEP_VERSIONS`, `INTEGRATIONS_SECRET_RETENTION_DAYS`.
* New defaults of 2026-11-27 (all optional): `LECTURE_FREE_UPLOADS_PER_WEEK`, `LECTURE_WEEK_STARTS_ON`, `LECTURE_QUOTA_TIMEZONE`, `CHAT_OFFER_EXPIRY_DAYS`, `WHATSAPP_DEFAULT_COUNTRY_CODE`, `DRIVE_IMPORT_ENABLED`, `DRIVE_IMPORT_MAX_BYTES`.
* AI: `GEMINI_API_KEY` (+ `GEMINI_*` model/timeouts), `OPENAI_API_KEY` (+ `OPENAI_*`).
* Google: `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_REDIRECT_URI`.
* Mail: `MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_SCHEME`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`; WebXceed: `TALIMI_EMAIL_ENABLED`, `TALIMI_EMAIL_ENDPOINT`, `TALIMI_EMAIL_API_KEY`, `TALIMI_EMAIL_FROM`, `TALIMI_EMAIL_FROM_NAME`, `TALIMI_EMAIL_QUEUE`.
* Realtime: `BROADCAST_CONNECTION`, `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET`, `REVERB_HOST`, `REVERB_PORT`, `REVERB_SCHEME`, `REVERB_ALLOWED_ORIGINS` (explicit origins, never `*`).
* WhatsApp (stays disabled until approved): `WHATSAPP_INTEGRATION_ENABLED`, `GREEN_API_ID_INSTANCE`, `GREEN_API_TOKEN`, `GREEN_API_WEBHOOK_SECRET`, `GREEN_API_API_URL`, `GREEN_API_TIMEOUT`.
* Infrastructure (unchanged, never editable in the UI): `APP_KEY`, `DB_*`, `QUEUE_CONNECTION=database`, `CACHE_STORE=database` (the Drive lock needs the `cache_locks` table, which exists), `SESSION_DRIVER`, `DB_QUEUE_RETRY_AFTER`.
* Payments: none. `PAYMENTS_FAKE`/`PAYMENTS_WEBHOOK_SECRET` stay unset; checkout stays disabled.

**Frontend (Vercel project `talimi-staging`, build time):** `VITE_API_BASE_URL` (`https://api-staging.talimi.co/api/v1`), `VITE_REVERB_APP_KEY`, `VITE_REVERB_HOST`, `VITE_REVERB_PORT`, `VITE_REVERB_SCHEME`. `VITE_SITE_URL` was tried and **removed**; do not set it.

**GitHub repository secrets/variables:** `VERCEL_TOKEN`, `VERCEL_ORG_ID`, `VERCEL_PROJECT_ID`, `QA_EMAIL`, `QA_PASSWORD`, `NOTIFY_WEBHOOK_URL` (optional); variable `DEPLOY_ALLOWED_ACTORS`. **Server files:** `C:\Talimi-Admin\allowed-actors.txt`, `C:\Talimi-Admin\secrets\github-deploy.token`.

## 4. Integration encryption keys, credential import and privileged admin — review

* **Key provisioning.** `php artisan integrations:keys generate` prints `INTEGRATIONS_ENCRYPTION_KEYS="v1:base64:..."`; the admin puts it with `INTEGRATIONS_ENCRYPTION_CURRENT=v1` into the server `.env` (same place as `APP_KEY`), then `php artisan config:cache`. Without a usable key the module refuses to store or read a secret (fail secure) and the Admin page says so; the application itself keeps working. AES-256-GCM, config read only through `config()` (no `env()` in application code).
* **Key loss = credentials lost.** Keep a sealed, offline copy of the key **separate from** the database backup. Staging and production keys must differ. A database dump restored elsewhere cannot be decrypted without the key and rows are environment-scoped.
* **Import.** `integrations:import-env` is a dry run (names and counts only); `--apply` snapshots what already works into encrypted version 1. `.env` is not modified, so a rollback of the module is "restore version / remove rows", the environment applies again unchanged.
* **Privileged admin.** `integrations:grant-permission <email> integrations.view integrations.test ...` (names: `view, configure, test, activate, disable, rollback, audit`, or `integrations.*`) is the only way to grant rights; there is no UI/API. The owner is `ADMIN_SEED_EMAIL` (config default `admin@talimi.co` if unset: **set it explicitly** on staging). Sensitive actions need a password re-confirmation (`INTEGRATIONS_REAUTH_TTL`, 600 s).
* **Caveat.** The module rollback note in `docs/integrations/DEPLOYMENT_GUIDE.md` (`migrate:rollback --step=2`) is only valid on a database where nothing newer was migrated; use section 8 instead.

## 5. Security gate — unresolved blockers

Carried from `SECURITY-GATE.md` (verdict **NO-GO**), unchanged by development:

| # | Blocker | Owner | Type |
|---|---|---|---|
| B9 | `IIS_IUSRS` has Full control on the CPA folder: Talimi PHP may be able to **modify CPA code/config** | CPA owner (ACL fix) or infra owner (separate VM) | **Critical, hard** |
| B4 | CPA `web.config` readable by `BUILTIN\Users` from Talimi PHP | CPA/server owner | Hard unless accepted in writing |
| B1/B2 | No branch protection/rulesets and no environment protection on GitHub Free private repo; repo secrets (esp. `VERCEL_TOKEN`) readable by any writer's workflow | Org owner (Team plan) or written acceptance | Hard |
| B3 | Repository secrets, `DEPLOY_ALLOWED_ACTORS`, `allowed-actors.txt` not yet created | Repo/server admin | Setup |
| B5-B7, B10 | Server set-up not applied; `Pull-Deploy`, accounts, artifact `digest` field and the Vercel prebuilt flow never executed; effective ACLs not measured | Server admin / dry run | Verify |
| B8 | Production infrastructure unspecified (workflow fails closed) | Owner | Out of scope |

New from this review: **N1** (Vercel Git integration), **N5** (services enable script also starts the Scheduler). Not blockers of the gate itself, but each must be handled before the first push (section 6) and before any service is enabled (section 11, phase 7).
Also open from the earlier audit: the CRM key found in history must be rotated (owner decision), and the mailbox/SPF/DKIM inputs for #65.

## 6. Vercel automatic deployment — verified from the repository

* `frontend/vercel.json` (HEAD and working tree): `git.deploymentEnabled = { "staging": true, "main": false }`. Commit `95d6c23` (2026-11-20) turned `staging` on and is **already on `origin/staging`**. `RELEASE.md` section 1 says both are `false`: that text is out of date.
* The workflows deploy the frontend themselves (`vercel pull` / `build` / `deploy --prebuilt --prod`, then verify the SHA and the `staging.talimi.co` alias). With the Git integration on, a push to `staging` would **also** create an ungated Vercel build of the same commit.
* `staging-deploy.yml` is manual only (`workflow_dispatch`), so a push does not start the pipeline, but it can start Vercel.
* **NOT VERIFIED** (no Vercel dashboard access here): whether the Vercel project is really connected to the GitHub repository, whether it has an "Ignored Build Step", and how Preview deployments of other branches are configured.

Safe procedure:

1. In the Vercel dashboard (project `talimi-staging` > Settings > Git) check the connected repository and the production branch; note it in the release record. Set an **Ignored Build Step** that exits 0 as belt and braces.
2. Create the first commit **alone**, on a branch cut from `origin/staging`, containing only `frontend/vercel.json` with `"deploymentEnabled": false` (or `{ "staging": false, "main": false }`). Merge it by pull request **before** any other change. Vercel reads the setting from the pushed commit, so that push itself should not deploy; confirm in the Vercel deployments list that no new deployment appeared.
3. Only after step 2, push the five release commit groups, on a branch (`release/2026-11-27`) and merge by pull request after `checks.yml` is green. Preview deployments of that branch are not production and do not move `staging.talimi.co`, but check Preview environment variables so a preview build never points at a real API.
4. Release the frontend only through **Staging Deploy** (manual, backend first, SHA verified). Update `RELEASE.md` to say so.

## 7. Existing deployment scripts reviewed against the new requirements

| Area | Finding | Verdict |
|---|---|---|
| `Deploy-Backend.ps1` | Verified `mysqldump` before any schema change (complete, not tiny, ends with "Dump completed", real Laravel dump), maintenance mode, `migrate --force`, `config:cache`, release marker, pool recycle (Talimi only), health + log scan, previous release files restored on failure, database never rolled back | Fits. Nothing to change |
| `MigrationGate.ps1` / workflow gate | Pending-vs-approved count gate (`approved_migration_count` must equal the plan run), destructive-operation approval, baseline must be trusted | Fits. The plan run must show **19** (or the number since the last verified release); the first release also needs the baseline step in `FIRST-RELEASE-BOOTSTRAP.md` |
| `lint-migrations.sh` | The 19 files contain no drop/truncate/delete in `up()`; the scripts added here contain no forbidden command (checked) | Fits |
| Artifact content | `backend.zip` includes `resources/brand/*`, excludes `tests/*`, `.env*`, `storage/*` | Fits |
| `.env` handling | Never touched by the deployer: new variables, `FRONTEND_URL` and the encryption key are manual server-admin steps | Documented in section 11 (phase 3) |
| One-off commands | `summaries:privatize-images`, `integrations:*`, the Free-plan row update are **not** run by the deployer | Manual, ordered steps in section 11 (phase 6) |
| `post-deploy-verify.mjs` | Checks SHA on both sides, health, plans, 401s, CORS, headers, SSR | Add after the first run (optional, not built): `GET /site.webmanifest` and `/brand/talimi-logo.png` 200, `POST /api/v1/offers/1/accept` unauthenticated = 401 |
| `Install-BackgroundServices.ps1 -Enable` | Starts the Scheduler together with the Queue-Worker | **Do not use `-Enable`.** See N5 and phase 7 |
| `Staging Rollback` workflow | Redeploys old **code only**, never touches the database | Correct and preferred; combine with the data steps in section 8 |
| `docs/release/RELEASE.md` | Says Vercel Git integration is off for staging | Out of date (N1) |
| Old migration `2026_11_06_140000_add_target_ref_to_forum_reports_table` | Its `down()` fails on MySQL (error 1553). It is a tracked, already-deployed migration; **never roll back that far** and do not edit it | Informational: another reason the rollback ladder never goes below the 19 new migrations |

## 8. Backup, schema compatibility and a data-preserving rollback strategy

**Never run a blind `migrate:rollback --step=19`.** Principle: the 19 migrations are additive ("expand"), so the safest rollback is **code only**; the schema stays, empty or unused.

**Backups (all verified before the change):**

1. Database: the deployer's own `pre-<sha>-<stamp>.sql` (mysqldump `--single-transaction --routines --triggers`, completeness and tables checked, SHA-256 logged). Take a second manual dump before the first release and run `RESTORE-DRILL.md` once into a scratch database.
2. Files: `storage\app` (uploads, **including `storage\app\public\summary-images`**), the live `.env`, `C:\Talimi-Staging\releases` (last 5 + `baseline`).
3. The integration encryption key: sealed offline copy, kept apart from the dump.
4. Export before any user-data fix: `SELECT id, email FROM users WHERE status='deactivated'` to a dated file.

**Ladder (use the lowest level that fixes the problem):**

| Level | When | Action | Data effect |
|---|---|---|---|
| L0 forward fix | a bug without data damage | fix, deploy again | none |
| L1 code rollback (preferred) | the new release misbehaves after `migrate` | (a) if any `status='deactivated'` rows exist: save their ids, then `UPDATE users SET status='suspended' WHERE status='deactivated'` (still locked out; restore later from the saved list after a forward fix); (b) **Staging Rollback** workflow (`both`), previous release; (c) if `summaries:privatize-images --apply` had run: copy `storage\app\private\summary-images` back to `storage\app\public\summary-images` | nothing is dropped; new tables stay unused |
| L2 selective schema undo | owner approval **and** a migration is proven wrong | `migrate:rollback --step=N` for the **last N migrations only** (N = the number to undo, normally 5 = the 2026-11-27 decisions), never 19; `down()` of #15 maps `deactivated` back to `suspended`. Rehearsed on SQLite and, via `mysql-verify.sh`, to be rehearsed on MySQL first | the data of the undone tables is lost: quota slots, offers + audit, phone verifications, participants, match reviews |
| L3 restore | MySQL left a half-applied migration (DDL commits implicitly) or corruption | restore `pre-<sha>.sql` into a **scratch** database first, verify, then (owner approval) swap. The deployer holds the site in maintenance during `migrate`, so nothing is written in that window | everything after the dump is lost: do this only before `artisan up` or accept the loss |

Compatibility notes that the ladder relies on: see the right-hand column of section 2 (the two that matter are #15 and #4 and the images in N3); Free users get a fresh monthly allowance after an L1 rollback (the weekly slots are ignored); open offers stay in the table and cannot be answered until the new code is back; auto-matched WhatsApp members keep access.

## 9. MySQL verification procedure (executed 2026-11-27 on a disposable MySQL 8.4.13 container; results in `audit/remediation/mysql-verification-2026-11-27.md`)

Prerequisites: MySQL 8 on a throw-away host/container (never staging, production or CPA), PHP 8.3 with `pdo_mysql`, the repository checked out, `mysql`/`mysqldump` clients.

1. `docker run --rm -d --name talimi-verify -e MYSQL_ROOT_PASSWORD=<random> -p 127.0.0.1:3307:3306 mysql:8` (or any local MySQL 8).
2. `MYSQL_HOST=127.0.0.1 MYSQL_PORT=3307 MYSQL_ADMIN_USER=root MYSQL_ADMIN_PASSWORD=<random> KEEP=1 bash deploy/scripts/mysql-verify.sh` — creates `talimi_verify_up_<stamp>` and `talimi_verify_fresh_<stamp>`, then proves: fresh migrate = 82; baseline (`BASE_REF`, the 63 tracked) + legacy rows -> backup complete -> migrate 19 -> data and typed phone intact, `users.status` is `varchar`, new tables/unique key/`cache_locks` exist -> `migrate:rollback --step=5` (new tables gone, deactivated -> suspended, first 14 kept) -> re-apply with nothing pending. Output ends `RESULT: n passed, 0 failed`.
3. `MYSQL_HOST=127.0.0.1 MYSQL_PORT=3307 MYSQL_DATABASE=<talimi_verify_up_...> MYSQL_USER=root MYSQL_PASSWORD=<random> node deploy/scripts/mysql-concurrency.mjs --n 8` — N real PHP processes at the same instant: (A) last weekly slot -> exactly 1 success, 3 slots; (B) cache lock -> exactly 1 winner; (C) same booking slot, different students -> exactly 1 session; (D) repeated accept of one offer -> still 1 session. Ends `ALL CONCURRENCY CHECKS PASSED`.
4. `docker stop talimi-verify`; record the two outputs in `audit/remediation/` (new file, do not edit historical reports) and tick the MySQL line in the readiness document.

**Result:** `mysql-verify.sh` 21/21 pass, `mysql-concurrency.mjs` 4/4 pass with 8 real PHP processes, full PHPUnit suite on MySQL green after the fixes below. Two real MySQL-only defects were found and fixed (rollback of migration #16; deadlocks on simultaneous uploads). Use `MYSQL_DOCKER=<container>` when the MySQL clients are not installed on the host. Any failure on MySQL is a release blocker.

## 10. Logical commit groups

Order matters; each commit should build and pass its own tests. Mapping of every file: `COMMIT-GROUPS-2026-11-27.csv` (columns: file, git status, group, split note).

| Commit | Content | Migrations | Files |
|---|---|---|---|
| C0 | **Only** `frontend/vercel.json` (Git auto-deploy off), merged on its own first (section 6) | - | 1 |
| 1 | Existing fixes + client-meeting requirements B1-B8, B10: planner/reminders/exams/milestones, profile + subscription, sidebar, study workspace, Ask AI panel, summary editor, document summaries, summary HTML guard + private images, role isolation, i18n | 1-5, 11 | 123 |
| 2 | Integration Management framework: `app/Integrations/**`, `IntegrationServiceProvider`, controllers, 5 artisan commands, config, `AGENTS.md` rule, frontend integrations, docs | 12, 13 | 69 |
| 3 | WhatsApp module (needs 2): models, webhook, `GreenApiClient`, jobs, summary service, controllers, UI | 6-10, 14 | 32 |
| 4 | Client-approved decisions 2026-11-27: deactivation, weekly quota, messaging policy, offers, Drive import, phone matching, Beautify, brand assets, PDF footer, strings, their tests/specs | 15-19 | 70 |
| 5 | Remaining tests/specs/support, docs, trackers, deploy scripts of this pass; regenerate `routeTree.gen.ts` last (`npx vite build`) | - | 92 |

49 files are shared between groups (list = `split-with-git-add-p` in the CSV), for example `routes/api.php`, `config/services.php`, `User.php`, `LectureIntake.php`, `AppShell.tsx`, `i18n-app.ts`, `record.tsx`, `dashboard.tsx`, `e2e/run-all.mjs`. Stage them with `git add -p` per group and run that group's tests before committing. Exclusions: section 1. Do not push before approval; do not merge to `main`.

## 11. Exact deployment sequence (staging; every step needs approval; nothing here was run)

**Phase 0 — gate.** Batches A-F of `SECURITY-GATE-RESOLUTION-2026-11-27.md` all PASS (Vercel sequencing, repository exposure, GitHub protection, CPA isolation, VPS hardening, first dry run); MySQL verification (section 9) is done; client inputs that block acceptance listed in section 13.

**Phase 1 — local, no push.** (1) Split commits C0, 1-5 as in section 10; (2) per group tests, then the full suite once: backend `php artisan test`, `npx tsc --noEmit`, `npx eslint src`, `npx vite build`; (3) build the manual package only if Path B is chosen (`MANUAL-RELEASE.md`; it must now list **82** migrations).

**Phase 2 — first push.** `git push origin <branch-with-C0>` -> pull request -> merge C0 only. Verify no Vercel deployment started. Then push `release/2026-11-27` with groups 1-5, open a pull request to `staging`; `checks.yml` must be green; merge. (A merge/push to `staging` runs **no** deployment: `staging-deploy.yml` is manual.)

**Phase 3 — server preparation (administrator).**
```powershell
# 1) backups (section 8) and the second manual dump + restore drill
# 2) edit C:\Talimi-Staging\backend\.env : FRONTEND_URL, ADMIN_SEED_EMAIL, INTEGRATIONS_ENCRYPTION_KEYS/CURRENT (generated below), optional new defaults (section 3)
php artisan integrations:keys generate            # prints the key line; paste it into .env, keep a sealed offline copy
php artisan config:cache
```
**Phase 4 — plan only.** GitHub > Actions > **Staging Deploy** > Run workflow: branch `staging`, SHA blank, `plan_only=true` (first release: also `bootstrap_baseline_sha`, see `FIRST-RELEASE-BOOTSTRAP.md`). Read the "Migration review" summary: the list must be exactly the files of section 2 (19, or the number since the verified baseline) and `Destructive operations found` = false.

**Phase 5 — deploy.** Run workflow again with `plan_only=false`, `approved_migration_count=<the number the plan showed>`, `approve_destructive_migrations=false`. The deployer: verified backup -> `artisan down` -> `migrate --force` -> `config:cache` -> `artisan up` -> health + log scan; then the frontend is built and deployed to Vercel and SHA-checked. On a red run follow `RELEASE.md` section 4 and section 8 here (L1 first).

**Phase 6 — post-deploy one-off steps (administrator, in this order).**
```powershell
cd C:\Talimi-Staging\backend
php artisan integrations:keys status
php artisan integrations:import-env                     # dry run: review names/counts
php artisan integrations:import-env --apply
php artisan integrations:grant-permission <owner email> integrations.*   # then narrower rights for other admins
php artisan tinker                                      # 6) Free plan row ONLY (print it first and save it):
#   $p = App\Models\Plan::where('code','free')->first(); $p->toArray();
#   $p->highlights = ['3 lectures / week','Up to 120 minutes per lecture','Basic AI summaries','Community access'];
#   $p->save();    # features (uploads_per_week, max_lecture_minutes) were already set by migration 2026_11_27_100001
php artisan queue:restart                                # only if the Queue-Worker task is running
```
Then run the live acceptance (section 12). **Last of all, after acceptance passes and the files are backed up:**
```powershell
php artisan summaries:privatize-images                  # dry run: counts
php artisan summaries:privatize-images --apply          # moves images to the private disk (N3)
```
**Phase 7 — services (separate approval).** Needed for #7 and background processing. Run `Install-BackgroundServices.ps1` **without `-Enable`**, then start only the Queue-Worker task by hand (`Start-ScheduledTask -TaskPath '\Talimi\' -TaskName 'Queue-Worker'`), keep `Scheduler` disabled (`Disable-ScheduledTask`), create `C:\Talimi-Staging\services.enabled` only if the deployer should `queue:restart`. Dispatch one test job first (`RELEASE.md` section 5). Reverb only with explicit `REVERB_ALLOWED_ORIGINS` and the IIS proxy rules of `REVERB-STAGING-FIX.md`.

**Go / no-go and rollback triggers:** any 5xx on `/up`, login, summary view or upload; `migrate` error (-> L3 before `artisan up`); wrong SHA on one side (re-run, else Staging Rollback); users locked out (check statuses). Rollback = section 8, L1.

## 12. Live acceptance checklist — the 17 incomplete original features

Use dedicated QA accounts (never real students). Record date, build SHA, result and evidence (screenshot or log line) next to each row. "Live" means on staging.talimi.co / api-staging.talimi.co. Mocked tests are **not** live proof.

| # | Feature | Pre-requisite | Steps | Pass when |
|---|---|---|---|---|
| 9 | Summary page | deployed frontend + backend | 20 hard reloads of one summary; a table summary; RTL (ar/he) summary; PDF download; footer address | body shown every time; table renders; PDF opens; footer `https://staging.talimi.co` |
| 11 | Mobile summary layout | deploy | open a table summary at 375/390/768 px | no horizontal page scroll; table scrolls inside its box; client decision on old summaries recorded |
| 32 | Booking & live sessions | QA mentor + student, mentor plan active | book via the booking screen and via a chat offer; complete before and after start; timezone label; two students book one slot | exactly one session per slot; completion before start refused (422); label correct |
| 33 | Reviews | completed session | student reviews with tags; reload; mentor Report; admin moderation; public page | tags persist; report reaches admin; archived review disappears publicly |
| 51 | Branding | deploy | check header, auth, collapsed sidebar, favicon in a real browser, `/app-icons`, PDF header icon, `site.webmanifest` | real artwork everywhere, no broken image; missing assets (dark logo, hi-res icon, og:image) listed as still pending |
| 52 | EN/AR/HE | deploy | walk the main student, mentor, admin screens in each language | no English leftovers, correct RTL; native reviewer's findings recorded |
| 62 | Google Drive | Google OAuth client, consent **by the account holder** of the authorised test account | connect, list/search, import an audio, a PDF and a text file, import the same file twice, disconnect | one lecture per file, no second allowance, files appear in the normal pipeline, disconnect revokes |
| 63 | WhatsApp | Green API credentials, webhook token, authorised test group, `WHATSAPP_INTEGRATION_ENABLED=true` | admin approves the group; student verifies the phone with the real code; sync participants; automatic membership; remove from group | joined automatically only with a verified number; removal revokes; admin override and audit work; no full numbers shown |
| 7 | Audio/video pipeline | queue worker + ffmpeg on the worker host | upload a large video and a long audio; interrupt one; retry a failed lecture | summary created; failures show clear states; a retry does not use another weekly slot |
| 68 | Queue worker | approval; **Scheduler stays off** | dispatch a test job; kill the worker mid-job and restart | job completes after restart; no job lost or duplicated |
| 4 | Google OAuth sign-in | OAuth client + consent test user | sign in with Google (new and existing user); denied consent | account created/linked; denial handled; no token in any URL |
| 39 | Calendar 2-way sync | consent + worker | create/edit/delete a booking and a reminder; edit in Google | no duplicates; both directions update |
| 41 | Connect/disconnect (settings) | consent | connect and disconnect in profile settings; revoke in Google | state matches Google, tokens removed |
| 60 | Google OAuth | same as #4 | as #4 | as #4 |
| 61 | Calendar API | consent | list/create/update/delete events through the app; quota/429 message | correct data, honest error text |
| 65 | E-mail | mailbox access for the test account, SMTP/WebXceed credentials, SPF/DKIM/DMARC | follow `EMAIL-VERIFICATION-RUNBOOK.md`: `talimi:test-email`, password reset, a notification | mail arrives (inbox, not spam), links point to `staging.talimi.co`, headers show SPF/DKIM results |
| 66 | API deploy | gate cleared, owner approval | the Phase 4-6 run itself; `post-deploy-verify.mjs`; rollback rehearsal once | green run, same SHA both sides, rollback works |

Also check live for the four features completed locally (#5 deactivation, #10 Beautify, #15 weekly quota incl. the Free plan row, #34 messaging + offers), because "Complete (local)" is not live acceptance.

## 13. Remaining external dependencies

Client: onboarding field lists, updated dashboard requirements, final landing page, native AR/HE review, Green API credentials + test group + webhook token, payment gateway and business rules, dark logo / higher-resolution icon / og:image, decisions on tables (#11), week boundary and the open free-plan policies. Accounts: consent by the holder of the authorised Google/mailbox account. Infrastructure/owner: CPA isolation decision, GitHub plan or written acceptance, server set-up, disposable MySQL, Vercel dashboard check, approval for deploy, the Queue-Worker and (separately, still refused) the Scheduler, rotation of the CRM key.
