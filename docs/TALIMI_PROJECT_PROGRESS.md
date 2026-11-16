# Talimi project progress (persistent memory)

Last updated: 2026-11-16. Source of truth for status is `audit/remediation/feature-status-2026-11-11.csv`; this file summarises it and records what was verified, what is blocked and what is waiting for a decision. Historical reports under `audit/` are not edited. Update this file after every completed task (rule in `AGENTS.md`). A test is marked passed only with evidence (a command or spec that ran and its result).

## 1. Baseline

| | Complete | Partial | Needs Live Test | Missing | Excluded |
|---|---|---|---|---|---|
| Tracker now (70 features, 68 in scope) | **44** | **9** | **14** | **1** | **2** |
| Baseline given by the owner for this file | 43 | 10 | 14 | 1 | 2 |

Difference: the owner's baseline treated #35 as 'implementation verification pending'. It was verified in the last task (see task log, 2026-11-16) and the tracker row is now Complete, so Complete is 44 and Partial is 9. Feature #35 scope as approved by the owner: hide Available Balance and Lifetime Earnings until payment functionality exists; keep This Month and Pending; keep Withdraw/Export disabled.

Latest client clarifications: received in the owner's message of 2026-11-16 (marketplace, payments, messaging, AI assistant). They are recorded and compared against the code in section 6A. They are not stored as a file in the repository. Client material that was reviewed: `docs/Talimi_Project_Status.xlsx` (client feature list), `docs/design-brief-lovable-prompt.md`, `docs/plans/*` (including `what-s-still-missing-2026-08-20.md`), and the Terms of Service and Privacy Policy text in `frontend/src/lib/i18n/marketing-content.ts`.

## 2. Verified work (evidence only)

### Batch 1-5 (committed; commit `d2ccf63`, on `origin/main` and `origin/staging`)
Source: `audit/remediation/development-verification-batch5-2026-11-13.md`, `audit/remediation/staging/go-no-go.md`.
- Backend PHPUnit 779/779 pass (4039 assertions). Frontend `tsc` 0 errors, ESLint 0 errors (11 warnings), production build passes.
- Browser regression (Chromium, disposable SQLite DB, local stubs): 472 passed, 0 failed, 1 deliberately skipped, 45 spec files.
- Permission matrix over every registered route (guest/student/mentor/admin): no 5xx, no wrong 401/403.
- Security fixes: Google sign-in account takeover (`email_verified`), Drive query injection, blog stored XSS, weak seeded accounts in production, login brute force, security headers.
- Migrations (slot_lock, forum report target_ref, users.google_email, users.bio, lectures.course_id SET NULL) verified up/down/up on disposable SQLite copies only. Not run on the real database or on MySQL.
- Read-only smoke script 16/16 against local servers. Never run against a real staging host from this repository's reports.

### Batch 6 (2026-11-16; uncommitted working-tree changes)
Each line names the spec or command that ran. Browser/e2e specs were run with `node e2e/run-all.mjs` against a disposable DB copy; booking-based specs used a migrated scratch copy (`--db-source`), the original DB hash `73921c45a05bb25a` was unchanged.
- #55 dashboard layout: `e2e/specs/b5-dashboard-overflow.spec.ts` 12/12 (EN/AR/HE x 375/390/768/desktop). Fix: `min-w-0` on dashboard grid items.
- #51 branding: `b5-branding.spec.ts` 4/4. Fix: `/app-icons` falls back when the official images are missing. Official files still missing.
- #52 languages: `b5-admin-mentor-i18n.spec.ts` 4/4 (later 2/2 mentor re-run incl. `/mentor`), `b5-admin-access-lang.spec.ts` 6/6 (admin routes EN/AR/HE, desktop+phone). Fixes: queue message, chart months, plan badge, toast region label.
- #36 mentor onboarding: `b5-mentor-wizard.spec.ts` 5/5, `b5-flow-guest.spec.ts` wizard cases 2/2, `flow-mentor-marketplace.spec.ts` 8/8 (earlier run), `i18n-parity.spec.ts` 5/5. Transcript, CV, OTP removed (owner option a); certificate required, 5 steps.
- #69 frontend unit tests: `unit-frontend-lib.spec.ts` 24/24 (browserless, esbuild-bundled modules, no new dependency).
- #16 video to MP3: `b5-video-to-mp3.spec.ts` 5/5 with the real ffmpeg.wasm in Chromium (CDN needed at runtime); MP3 decoded and played back.
- #47 native Android: manual emulator run (Android 16, staging-only debug APK, real adb touches, device screenshots reviewed). Passed: signed-in dashboard, bottom nav, scrolling, keyboard, safe areas, EN/AR/HE RTL. Not covered: iOS, physical devices, cutout devices.
- #35 mentor dashboard/earnings: `b5-mentor-dashboard.spec.ts` 6/6 (real data, accept, price edit, hidden Available/Lifetime, AR/HE), `i18n-parity.spec.ts` 5/5, AR/HE hard-coded-English scan 2/2; `tsc` 0 errors, ESLint 0 errors.
- #68 queue worker: `php artisan test --filter QueueAndRealtimeConfigTest` 7/7 (config only). Not verified on a worker host.
- G1 meeting link in chat (client request, not in the 70-feature list): `php artisan test --filter SessionShareLinkTest` 10/10 (59 assertions); `--filter "SessionB4Test|SessionShareLinkTest"` 35/35; `--filter AuthAndAdminAccessTest` 11/11 (route matrix); e2e `b5-meeting-link-chat.spec.ts` 4/4 plus the existing `b5-mentor-sessions.spec.ts` 5/5 and `flow-session-messaging.spec.ts` 6/6 re-run together (15/15, base phase, migrated scratch DB copy); `tsc` 0 errors, ESLint 0 errors on the touched frontend files. Details in `audit/remediation/client-requested-items-2026-11-16.csv`.
- Fake meeting link fix (2026-11-16): accepting a session no longer stores a made-up `meet.google.com/lookup/talimi-<id>` link; rows saved with it read as 'no link' (model accessor, data untouched); accept accepts only https links; sessions without a link show 'Meeting link pending' (student sessions, provider sessions, provider dashboard) instead of a Join button; providers add a real link through the G1 share dialog or the accept API. Tests: `php artisan test --filter "SessionB4Test|SessionShareLinkTest|AuthAndAdminAccessTest|B5MentorTest|ProviderEntitlementTest|B5GoogleCalendarJobsTest"` 85/85 (808 assertions); e2e `b5-meeting-link-chat` 4/4 + `b5-mentor-sessions` 5/5 + `flow-booking` 7/7 = 16/16 PASS (base phase, migrated scratch DB copy); `tsc` 0, ESLint 0 on touched files. `flow-booking.spec.ts` now asserts that accepting leaves `meeting_url` null.
- Student chat overflow fix (2026-11-16): reproduced at 390 px (EN 197 px, AR 235 px with a very long provider name; originally 16-30 px with normal names). Cause: the chat root grid had no column template below `lg`, so the conversation-list card grew to its content width and `truncate` could not shrink. Fix in `LiveMessages.tsx`: `grid-cols-[minmax(0,1fr)]` (and `lg:grid-cols-[320px_minmax(0,1fr)]`) plus `min-w-0` on both cards; chat behaviour unchanged. Tests: new `b5-chat-overflow.spec.ts` 9/9 PASS (EN/AR/HE x 375/390/768, student and provider, list, thread with a very long unbroken word and link, send a message, back button, composer inside the screen; the first run's 9 failures were a test locator hitting the hidden list preview and were fixed in the test, not the app); `flow-session-messaging` 6/6 and `b5-meeting-link-chat` 4/4 re-run after the fix and passed; `tsc` 0, ESLint 0. The chat has no attachment feature, so none was tested.
- Client test accounts command (2026-11-16, finalised and committed as `6874a48` on `staging` (first made as `6c16f8e`; the branch was later rebased by someone else and local `staging` now equals `origin/staging`, so it has been pushed; whether the staging deploy workflow deployed it to the VPS is unverified), NOT yet run on staging): `php artisan talimi:create-test-accounts` (`backend/app/Console/Commands/CreateTestAccounts.php`), `e2e/smoke/verify-test-accounts.mjs`, runbook `audit/remediation/staging/client-test-accounts.md`. Accounts: `student@talimi.co`, `mentor@talimi.co`, `admin@talimi.co`. Rules: staging-only guard (`--staging-host` must equal the APP_URL host and contain `staging` or be local; production hosts refused); a plan of all three e-mails is built first; existing users are never modified or reset; a role conflict stops everything (exit 1); if some accounts exist and others do not, nothing is created unless `--skip-existing` (exit 2 for existing accounts left to the owner); `--dry-run` prints the plan, every EXISTS/CONFLICT with id, status and creation date, and what a real run would do; each new account gets its own random 20-character password (lower, upper, digit, symbol) shown once, stored hashed only, never in a file, log or the repository. Tests: `php artisan test --filter CreateTestAccountsTest` 8/8 PASS (109 assertions, in-memory DB): refusal without confirmation and on mismatched, production or non-staging hosts; dry run creates nothing; dry run reports an existing admin (exit 2, id, `NO password will be issued`, seeder hint) and a role conflict (exit 1) before anything is created; real run refuses while an admin exists unless `--skip-existing`, and then creates only the student and provider while the admin keeps its hash, name and role; a role conflict stops everything even with `--skip-existing`; three roles with distinct strong hashed passwords; provider approved, listed, plan active, 5 availability rules; each login returns its role; admin API 200 and student/provider 403; idempotent re-run changes nothing; `--only`. Earlier local end-to-end: `verify-test-accounts.mjs` 20/20 against a local API on a disposable copy of the local database. Real data check on that copy: the dry run reports the seeded `admin@talimi.co` (id 3, active, created 2026-09-23) as EXISTS with exit 2 and a real run without `--skip-existing` creates nothing. Original local DB hash unchanged (`73921c45a05bb25a`); no password displayed or stored; scratch files deleted. **Not verified on the real staging environment**: the accounts do not exist there and no account was created by this work.
- Release of `admin@talimi.co` from existing Mentor ID 4 (2026-11-16, prepared, uncommitted, NOT run on staging): the real staging dry run reported `student@talimi.co` and `mentor@talimi.co` free and `admin@talimi.co` owned by Mentor id 4. New command `php artisan talimi:release-account-email` (`backend/app/Console/Commands/ReleaseAccountEmail.php`, shared guard `Concerns/RequiresStagingHost.php`, which `talimi:create-test-accounts` now also uses): staging-only; reports by default; `--apply` needs `--confirm-disposable` and the exact owner approval phrase printed for that account and host; the account must match `--user-id`, `--expect-email` and `--expect-role`; admins are never moved; it refuses automatically on any order, completed session or review and prints the account details and counts of related data for the owner to judge (code cannot prove an account is disposable); it changes only `users.email` to `archived-user-<id>-<hex of original>@archive.invalid` and deletes nothing; `--restore` gives the address back only to a matching archived account and only while the address is free. Tests: `php artisan test --filter "ReleaseAccountEmailTest|CreateTestAccountsTest"` 17/17 PASS (182 assertions, in-memory DB), including: default is read-only, exact match required, refusal on completed session or order, apply refused without the flag or the exact phrase, only the e-mail changes (profile, availability, chats, password untouched), all three new accounts creatable afterwards, restore refused while the address is taken and working once free. The report format was also run on a scratch copy of the local database (original DB hash unchanged, `73921c45a05bb25a`). **Not done:** inspection of the real Mentor ID 4, the release, creation of the three accounts, and the real-staging login, permission and dashboard checks: all need the owner's approval and a run on the VPS. VPS commands, rollback and verification: `audit/remediation/staging/client-test-accounts.md` section 8.
- Real VPS inspection of Mentor ID 4 (owner's run of `talimi:release-account-email`, commit `b20a7b6`, 2026-11-16): the report showed the account as id 4, Miyas Nassar, `admin@talimi.co`, role mentor, status active, provider status pending, then **failed** with `SQLSTATE[42S22]: Unknown column 'mentor_id' in 'session_reviews'`. Nothing was changed on staging by that read-only run. Cause: `session_reviews` has `mentor_session_id`, `mentor_profile_id` and `student_id`, not `mentor_id`; the tests ran on SQLite, which silently treats an unknown double-quoted column as a string, so they passed while MySQL raised the error. Fix (uncommitted until the commit that follows this entry): reviews are counted through the account's student-side reviews, its provider profile and, indirectly, its sessions; every table and column the inspection reads is verified against the real schema first (`ReleaseAccountEmail::REQUIRED_COLUMNS`) and every query column is re-checked at query time; a missing table or column, or any failed query, stops the command with `REFUSED: the safety inspection cannot be done ...`, no plan and no change, and a reminder not to treat the account as disposable; the report states that the counts are evidence, not proof of a disposable account. All other count queries were checked against the real migrated schema (listed with `Schema::getColumnListing` on a throw-away migrated database): `orders`, `mentor_sessions`, `conversations`, `conversation_messages`, `forum_threads`, `forum_replies`, `calendar_events`, `lectures`, `courses`, `books`, `notifications`, `student_verifications`, `support_reports`, `personal_access_tokens`, `mentor_profiles`, `mentor_availability` all matched; only `session_reviews` was wrong. Tests: `php artisan test --filter "ReleaseAccountEmailTest|CreateTestAccountsTest"` 21/21 PASS (278 assertions, SQLite only; no MySQL available here). Still blocked: the fixed command must reach the VPS and the owner must re-run the read-only inspection; Mentor ID 4 is therefore still NOT assessed for eligibility, and no user or record was modified.
- Not re-run in batch 6: the full backend suite and the full browser regression. Backend files changed only for G1 and the fake-link fix (one route, `SessionController`, the `MentorSession` model accessor, tests); the focused backend tests above passed.

## 3. 70-feature status

Blocker text is given for every feature that is not Complete. Statuses are unchanged by the 2026-11-16 clarifications review.

| # | Area | Feature | Status | Blocker / note |
|---|---|---|---|---|
| 1 | Auth & Accounts | Register / login / logout | Complete |  |
| 2 | Auth & Accounts | Onboarding flow | Complete |  |
| 3 | Auth & Accounts | Forgot / reset password | Complete |  |
| 4 | Auth & Accounts | Google OAuth sign-in | Needs Live Test | Needs a Google Cloud staging OAuth client + test account (credential). Verified only against mocks/stub. |
| 5 | Auth & Accounts | Profile edit, password change, avatar, delete account | Partial | Client decision: what 'delete account' means (today it only suspends). Privacy page promises export/delete from Settings; no data-export exists. |
| 6 | Auth & Accounts | Student verification (proof upload + admin review) | Complete |  |
| 7 | Recordings & Summaries | Audio/video upload + processing pipeline | Needs Live Test | Needs live AI provider (Gemini key + spend cap) and ffmpeg on the worker host. |
| 8 | Recordings & Summaries | AI summary generation | Needs Live Test | Needs Gemini (or OpenAI) API key + spend cap. Mocks only so far. |
| 9 | Recordings & Summaries | Summary page (HTML, RTL, per-block direction) | Complete |  |
| 10 | Recordings & Summaries | Beautify / clean markdown | Partial | Client decision: keep client-side clean-up or add a server/AI path (costs money). |
| 11 | Recordings & Summaries | Mobile-friendly summary layout | Partial | Client decision: allow tables in summaries (sanitiser flattens them). No overflow today. |
| 12 | Recordings & Summaries | Ask AI on summary | Needs Live Test | Needs AI key; client decision on cost cap and 'require a summary' (flags built, OFF). |
| 13 | Recordings & Summaries | Question generation from summary | Needs Live Test | Needs AI key (mocks only). |
| 14 | Recordings & Summaries | New course/folder appears in Summaries filter | Complete |  |
| 15 | Recordings & Summaries | Free plan 120-minute monthly cap | Partial | Client decision: monthly 120-minute rule and unknown-duration handling (ledger built, flag OFF). |
| 16 | Recordings & Summaries | Video to MP3 client conversion (65MB) | Complete |  |
| 17 | Recordings & Summaries | Warn on logout / tab close during upload | Complete |  |
| 18 | Courses & Books | Dedicated Courses page (CRUD, colors, links) | Complete |  |
| 19 | Courses & Books | Book upload (title + PDF/EPUB), signed download | Complete |  |
| 20 | Courses & Books | Book drag & drop upload | Complete |  |
| 21 | Courses & Books | 'Other' language free-text on books | Complete |  |
| 22 | Courses & Books | New book appears in My Books immediately | Complete |  |
| 23 | Study Tools | Flashcards CRUD + folder/book indexing | Complete |  |
| 24 | Study Tools | Spaced repetition (SRS) | Complete |  |
| 25 | Study Tools | Glossary CRUD + AI generation | Needs Live Test | CRUD verified; AI generation needs AI key. |
| 26 | Study Tools | Public sharing tokens | Complete |  |
| 27 | Community | Forum threads, replies, reactions | Complete |  |
| 28 | Community | Reporting + admin moderation queue | Complete |  |
| 29 | Community | Mentor badge on forum posts | Complete |  |
| 30 | Mentors & Sessions | Mentor profiles & availability | Complete |  |
| 31 | Mentors & Sessions | Timezone-aware slots + exceptions | Complete |  |
| 32 | Mentors & Sessions | Booking & live sessions | Complete |  |
| 33 | Mentors & Sessions | Reviews | Complete |  |
| 34 | Mentors & Sessions | Real-time messaging (long polling) | Partial | Client decision: who may start a chat (flag OFF); Reverb credentials for live realtime. Long-polling verified. |
| 35 | Mentors & Sessions | Mentor earnings screens | Complete |  |
| 36 | Mentors & Sessions | Mentor/provider onboarding submission | Complete |  |
| 37 | Mentors & Sessions | Provider plan entitlement gating | Complete |  |
| 38 | Calendar | Calendar page + weeks (Sun-Sat) | Complete |  |
| 39 | Calendar | Google Calendar 2-way sync | Needs Live Test | Needs Google Cloud staging project; checklist ready (live-verification-google-calendar-checklist.md). |
| 40 | Calendar | Timezone correctness (Asia/Jerusalem) | Complete |  |
| 41 | Calendar | Connect/disconnect in profile settings | Needs Live Test | Needs Google Cloud staging project (same checklist). |
| 42 | Admin | Admin dashboard on live data | Complete |  |
| 43 | Admin | Student verification queue | Complete |  |
| 44 | Admin | Student directory | Complete |  |
| 45 | Admin | Blog / marketing content | Complete |  |
| 46 | Admin | Provider application review | Complete |  |
| 47 | App Shell & UX | Mobile app-like navigation & safe areas | Complete |  |
| 48 | App Shell & UX | Assistant Bot (option tree) | Complete |  |
| 49 | App Shell & UX | Assistant free-text chat | Partial | Needs AI key (own throttle verified with mocks). |
| 50 | App Shell & UX | Issue reporting | Complete |  |
| 51 | App Shell & UX | Branding: logo, favicon, icons page | Partial | Needs official logo/icon files (only on the old design host); social image and iOS launcher icon are placeholders. |
| 52 | App Shell & UX | Multi-language EN / AR / HE | Partial | Needs native Arabic/Hebrew reviewer. No native review has happened; strings added by Claude are unreviewed. |
| 53 | App Shell & UX | Language selector polish | Complete |  |
| 54 | App Shell & UX | Global search | Complete |  |
| 55 | Dashboard | Layout & cards | Complete |  |
| 56 | Dashboard | Weekly goal (real data) | Complete |  |
| 57 | Dashboard | Study streak (real data) | Complete |  |
| 58 | Dashboard | Recent summaries / courses (real data) | Complete |  |
| 59 | Integrations | Lovable AI (summaries, questions, glossary, Ask AI) | Needs Live Test | Needs AI key (naming drift only; Gemini default, OpenAI optional). |
| 60 | Integrations | Google OAuth | Needs Live Test | Needs Google OAuth client (same as #4). |
| 61 | Integrations | Google Calendar API | Needs Live Test | Needs Google Cloud staging project (Calendar API). |
| 62 | Integrations | Google Drive | Partial | Client decision: Drive import rules (types, size, quota). Browse/search verified with mocks; real Drive needs Google project. |
| 63 | Integrations | WhatsApp summaries | Missing | Scope decision: is WhatsApp in scope; provider and costs. Only a static design page exists (see conflicts C3). |
| 64 | Integrations | Payments / checkout / webhooks | Excluded | Excluded by the client workbook ('Excluded from current scope'). Safe by default: webhook off, checkout 503, fake mode never in production. |
| 65 | Integrations | Email notifications | Needs Live Test | Needs rotated WebXceed CRM key + live delivery check; password-reset mail needs SMTP/provider credentials. |
| 66 | Infrastructure | Laravel API on api.talimi.co, nginx/Forge deploy | Needs Live Test | Needs server access, DNS/TLS and approval for production; MySQL 8 unverified. |
| 67 | Infrastructure | CORS for *.talimi.co + Lovable preview | Complete |  |
| 68 | Infrastructure | Queue worker (timeout 1800) | Needs Live Test | Config verified in code/tests; needs the Windows staging host (C:\Talimi-Staging is absent on this machine) and approval to run Install-BackgroundServices.ps1. |
| 69 | Infrastructure | Automated tests (PHP/frontend/E2E) | Complete |  |
| 70 | Excluded / Later | Student levels & perks | Excluded | Excluded by the client workbook ('Excluded from current scope'). |

### 3A. Client-requested items outside the 70-feature tracker

Source of truth: `audit/remediation/client-requested-items-2026-11-16.csv` (these do not change the 44/9/14/1/2 counts).

| Id | Item | Status | Blocker |
|---|---|---|---|
| G1 | Provider shares a meeting link with the student in chat (manual) | **Done (verified)** | Client to confirm that pasting any https link is intended (Q5) |
| G2 | Provider-to-student ratings | Not started | Q7 |
| G3 | Private anonymous feedback to admins | Not started | Q8 |
| G4 | Paid consultation offers in chat | Blocked, not approved | Q1, Q10 |
| G5 | Assistant: assignments, deadlines, goals, reminders | Blocked, decision | Q11 |
| G6 | Assistant: wellbeing suggestions | Blocked, decision | Q11 |
| G7 | Assistant: recommend and book providers | Blocked, decision | Q11 |
| G8 | Configurable commission | Blocked, not approved | Q1-Q3 |

## 4. Staging, CI/CD and deployment

- Branches: local `staging` equals `origin/staging` (`de056fd`, 2026-11-13). `main` and `staging` on origin both contain batch 5 (`d2ccf63`). Other contributors pushed hardening commits on 2026-11-13 (CORS caching, security headers, 404 for non-numeric ids, logo/plan fallbacks, release scripts, AGENTS.md/README edits).
- Uncommitted local work (not pushed): batch 6 source/test/tracker changes (see section 2) including G1 (`backend/routes/api.php`, `SessionController::shareLink`, `SessionShareLinkTest.php`, `LiveMessages.tsx`, `mentor.sessions.tsx`, `sessions-api.ts`, dictionary keys, `b5-meeting-link-chat.spec.ts`, `client-requested-items-2026-11-16.csv`), the fake-link fix (`MentorSession.php`, `sessions.tsx`, `mentor.index.tsx`, `social.ts`, `flow-booking.spec.ts`) and the chat overflow fix (`LiveMessages.tsx`, `b5-chat-overflow.spec.ts`), `mobile/capacitor.config.ts` (staging override via `TALIMI_CAP_ENV=staging`; default still the beta site), `audit/remediation/external-requirements-by-feature-2026-11-16.md`, and the pre-existing untracked CI/CD work (`.github/`, `deploy/`, `docs/release/`) plus modified `.gitignore`, `backend/composer.lock`, `frontend/vercel.json`. All of it must be preserved. Nothing here was committed, pushed or deployed by batch 6.
- CI/CD files (`.github/workflows`): `checks.yml` (pull requests to staging/main; focused checks), `staging-deploy.yml` (every push to `staging`: checks, migration gate, deploy backend then frontend, live verification, release record), `staging-rollback.yml` (code-only), `_deploy-staging.yml` (reusable: guard, backend artifact, wait for server, Vercel, verify, finalize), `full-regression.yml` (weekly/on demand; UNVERIFIED in CI), `production-deploy.yml` (NOT ACTIVE; fails closed; no production domains, project, server, database or credentials exist).
- **CI/CD implementation status (2026-11-16): PREPARED, NOT OPERATIONAL. Nothing in it has run live.** Design: GitHub-hosted runners build and test; the Windows VPS has NO self-hosted runner and PULLS a run artifact through the admin-owned `C:\Talimi-Admin\Invoke-PullDeploy.ps1` (provenance checks: staging branch, allowed actor, run-bound artifact digest, CI jobs succeeded, SHA live check). Repository path in all files: `eazisol/talimi-code`. Server paths: `C:\Talimi-Staging`, `C:\Talimi-Admin`. Details: `docs/release/RELEASE.md`, `SERVER-SECURITY.md`, `SECURITY-GATE.md`.
- Server scripts (`deploy/windows/`): `Setup-Server.ps1` (dry run by default; `-Apply` NOT approved), `Harden-TalimiPool.ps1` (dry run by default; sets `manualGroupMembership=true` on the Talimi pool only; NOT approved to apply), `Audit-Isolation.ps1` (read-only), `Deploy-Backend.ps1`, `Invoke-PullDeploy.ps1`, `Recycle-Staging-Pool.ps1`, `Install-BackgroundServices.ps1`, `Run-QueueWorker/Scheduler/Reverb.ps1`. Tasks register disabled. All run only on the VPS; none has run there.
- **Windows VPS dry-run findings (reported by the server admin, 2026-11-16; no server change applied):** Talimi-Staging = ApplicationPoolIdentity, manualGroupMembership=false, anonymous identity = IUSR, only Talimi-Staging uses the pool, required Laravel read/write directories OK, **backend/app is WRITABLE by the pool (security defect)**. Fixes prepared in the repo (uncommitted, NOT run on the VPS): Harden-TalimiPool.ps1 helper renamed Ac -> Invoke-TalimiAppCmd (Ac is the Add-Content alias); fail-closed code-write preflight (exit 3) that names the granting ACE and also fails on pool/Users ownership; anonymous identity IUSR -> pool identity applied automatically with validation (health, static file, php-cgi owner) and automatic rollback; Setup-Server.ps1 now also removes IIS_IUSRS and IUSR from the Talimi tree, sets the tree owner to Administrators and no longer writes a file during a dry run. Verified offline: Harden -SelfTest 12/12, both scripts parse with 0 errors, Setup-Server dry run prints 22 icacls commands, all inside Talimi roots, no grant to Users/Everyone/Authenticated Users/IIS_IUSRS, no Full control to non-admins. **Users-read exposure of CPA remains; full CPA isolation is not achieved.** Order on the VPS: SelfTest, preflight (expected to fail), Setup-Server dry run, then -Apply and Harden -Apply each only after approval (docs/release/SECURITY-GATE.md section 9).
- **Pre-Apply safety fixes (2026-11-16; prepared, NOT applied on the VPS):** the real VPS preflight found 41 of 50 objects writable through inherited BUILTIN\Users. Verified on a disposable folder: icacls /save stores names relative to the PARENT, so the earlier documented rollback command (icacls C:\Talimi-Staging /restore ...) was WRONG (restore base is the parent) and icacls /save does not store owners. Fixes: new AclTools.ps1 / Restore-TalimiAcl.ps1 / Test-AclRollback.ps1; Setup-Server.ps1 rewritten to be idempotent (existing accounts and tasks kept, password never reset, Administrators/IIS_IUSRS members refused), to take a verified backup of DACLs and owners before any change (original never overwritten), to fail closed on every icacls error (the old script ignored them), to refuse reparse points (icacls /T follows links), to change owners only where the owner is Users/Everyone/IUSR/pool/worker, and to refuse -Apply until the site anonymous identity is the pool identity; Harden-TalimiPool.ps1 gains -AnonymousOnly (step 1) and a real static-file check. Offline evidence: Test-AclRollback.ps1 19 checks pass, 2 SKIP (native icacls /restore and owner write need Administrator); Harden -SelfTest 12/12; 13 scripts parse with 0 errors; Setup-Server dry run keeps an existing account, refuses an Administrators member, creates nothing. Order on the VPS: Harden -AnonymousOnly -Apply, Setup-Server -Apply, Harden -Apply (SECURITY-GATE.md section 10). Not verified on the VPS. CPA Users-read exposure remains.
- **Static-file health check fix (2026-11-16):** on the real VPS the hardening health check selected public/.htaccess; GET /.htaccess returns 404 on IIS (expected), so a healthy change was rolled back automatically (/up and /api/v1/plans were HTTP 200). Harden-TalimiPool.ps1 now picks the asset with an allow-list (Get-SafeStaticAsset / Test-SafeStaticName): visible files only, names like talimi-health.txt, favicon.ico, robots.txt (.txt/.ico/images/css/js/fonts), never dot-files, .htaccess, web.config/config, .env, .php, .ini, keys, logs, sql or backups. Preferred asset is the new dedicated backend/public/talimi-health.txt whose body must equal talimi-static-health-ok exactly; otherwise favicon.ico/robots.txt must return HTTP 200. If no safe asset exists the PREFLIGHT fails closed (exit 3) with the command to create the health file, and the apply step also throws (then auto-rollback). API checks, php-cgi owner check, automatic rollback and the code-write gate are unchanged. Evidence: Harden -SelfTest now 17 checks pass (5 new for asset selection), Test-AclRollback still passes (2 SKIP need Administrator), script parses with 0 errors, lint ok. Not re-run on the VPS: the file must be deployed or created there, then Harden re-run. CPA Users-read exposure remains; NO-GO.
- Verified for the CI/CD commit (evidence): 10 `.ps1` files parse with 0 errors (PowerShell parser); 6 workflow YAML files parse (js-yaml) after fixing a stray control character in `_deploy-staging.yml` that had made it invalid; `node --check deploy/scripts/post-deploy-verify.mjs` ok; `deploy/scripts/lint-migrations.sh` exit 0 (no forbidden DB commands); `composer validate` ok; `composer audit --no-dev --locked` no advisories; backend `php artisan test` 793/793 (4113 assertions) on the working tree (includes other uncommitted batch work); no `self-hosted` runner references; no old repository path in code; no secrets in the new files. `post-deploy-verify.mjs` earlier ran read-only against live staging: 7 passed, 0 failed, 1 known-open (`/study/due`). Audit-Isolation was exercised only on a temp folder; the Windows scripts, Actions workflows and the Vercel prebuilt flow have NOT run.
- `backend/composer.lock`: security update (laravel/framework 13.26.1 to 13.42.0, brick/math 0.18 to 1.0.0, symfony, flysystem, commonmark, phpseclib and others) to clear a critical framework advisory; `composer.json` unchanged. Passing suite above.
- **Security blockers (see `docs/release/SECURITY-GATE.md`):** (B1/B2) GitHub Free private repo: no branch protection, environment protection not provable, secrets readable by anyone with write access; (B9/B4) CPA folder grants `BUILTIN\IIS_IUSRS` Full control and `Users` read, so Talimi PHP can read (and with the default pool token, write) CPA files; needs the CPA owner's ACL correction or a separate VM; (B10) real pool settings/effective access not yet measured; (B6) artifact `digest` unproven; (B7) nothing executed end-to-end. Verdict NO-GO.
- **Remaining deployment steps (all need separate approval):** CPA owner decision; run `Harden-TalimiPool.ps1` dry run and `Audit-Isolation.ps1` on the VPS; GitHub plan decision, repository secrets (`VERCEL_TOKEN`, `VERCEL_ORG_ID`, `VERCEL_PROJECT_ID`) and `DEPLOY_ALLOWED_ACTORS`; `Setup-Server.ps1` dry run review then `-Apply`; server token; `mysqldump` restore test; push the commit; first manual dry-run deploy; then enable `Pull-Deploy`. Production stays off.
- Live staging hosts: `https://staging.talimi.co` (frontend) and `https://api-staging.talimi.co` (API) answered HTTP 200 on 2026-11-16; the staging frontend bundle references only the staging API. A staging-only Android build was run against them; one throwaway student exists there (`e2e-native47-1794820138@example.test`, owner may delete it).
- Client test accounts on staging: `student@talimi.co`, `mentor@talimi.co`, `admin@talimi.co` are NOT created. The create command is in `origin/staging` (commit `6874a48`; pushed by someone else; whether the deploy workflow put it on the VPS is unverified). The release command is new and uncommitted. To use them: the owner approves committing/deploying the release command and runs the commands in `audit/remediation/staging/client-test-accounts.md` on the Windows VPS (dry run first). Expected conflict: `AdminSeeder` creates `admin@talimi.co` by default, so staging probably already has it. The command will report it (id, status, created) and will not overwrite it or reset its password; the owner decides whether to use that admin's existing password or another admin address. No passwords exist in the repository or in this file. Update: the real staging dry run found `admin@talimi.co` owned by existing Mentor ID 4 (student and mentor addresses are free). The release procedure for that address is prepared but not run (see section 2 and the runbook, section 8); it requires the owner's explicit approval after reading the inspection report of ID 4.
- Staging Deploy workflow check (2026-11-16, read through the GitHub API with `gh`): the release-command commit was rebased on origin and is now `b20a7b6` (content identical to the local `ca52101`; `git diff ca52101 b20a7b6` is empty). Its `Staging Deploy` run (`43869677272`) and every earlier run on `staging` (`9952d4f`, `45cf120`, `5e64eba`, `6874a48`) ended **`startup_failure`**: GitHub shows 'This run likely failed because of a workflow file issue', no jobs were created and there is no log, so **nothing was checked and nothing was deployed**. The exact GitHub validation message is not available through the API. Most likely cause, found by reading the files: `.github/workflows/_deploy-staging.yml` job `backend` requests `statuses: read`, but both callers (`staging-deploy.yml` job `deploy`, `staging-rollback.yml`) grant only `contents: write` and `issues: write`, and a reusable workflow cannot be given more permissions than its caller grants. Proposed fix (NOT applied, CI/CD files untouched): add `statuses: read` to the `permissions:` of the calling `deploy` jobs. Consequence: the new commands are not on the staging VPS through the pipeline, and Mentor ID 4 could not be inspected (no authorised access to the staging server or database from this workstation).
- The Windows staging worker host `C:\Talimi-Staging` does not exist on this machine. Worker, scheduler and Reverb scripts are in `deploy/windows/`; tasks install disabled by default.
- Unverified anywhere: MySQL 8 behaviour (all tests ran on SQLite), the five pending migrations on a real database, the production worker/scheduler/Reverb, live AI/Google/CRM/mail providers.
- Release verdict (`audit/remediation/staging/go-no-go.md`): staging CONDITIONAL GO; production NO-GO until live checks pass. The WebXceed CRM key is in git history and must be rotated by its owner.

## 5. Client decisions

### Approved
| Decision | Source |
|---|---|
| Payments/checkout/webhooks and student levels/perks are excluded from current scope | Client workbook (`docs/Talimi_Project_Status.xlsx`), tracker #64, #70 |
| Mentor onboarding: remove Transcript, CV and phone OTP; keep the certificate upload and admin approval | Owner, 2026-11-16 (#36 option a) |
| Mentor earnings: hide Available Balance and Lifetime Earnings until payment functionality exists; keep This Month and Pending; Withdraw/Export stay disabled; no payments, payouts or pricing rules | Owner, 2026-11-16 (#35) |
| Temporary staging-only Android test build; one throwaway staging student through the signup UI | Owner, 2026-11-16 (#47) |
| Default-OFF flags stay OFF until decided (monthly minutes, chat start, Ask-AI cap, account deletion, Drive import) | Standing rule in batch reports |

### Unresolved (do not assume)
Account deletion semantics (#5); Beautify server/AI path (#10); tables in summaries (#11); monthly free-plan minutes (#15); who may start a chat (#34); Drive import rules (#62); WhatsApp scope (#63); Ask-AI cost cap and policy (#12); what to show for balance/lifetime once payments exist (#35); token in localStorage versus cookies; `LECTURE_RESCUE_QUEUED_AFTER`. Plus the scope conflicts below and the eleven open questions in section 6A.4.

## 6. Scope conflicts recorded for clarification (nothing changed, nothing assumed approved)

| # | Conflict | Where | Question for the client |
|---|---|---|---|
| C1 | Payments are excluded in the workbook and tracker, but Terms section 4 says Talimi 'facilitates bookings and payments', section 5 says fees and session prices are shown 'before checkout' with refunds via support, and Privacy says data is shared with 'payment providers'. The pricing page lists paid plans and the API has checkout routes (checkout returns 503; no provider). The Aug-2026 plan `what-s-still-missing-2026-08-20.md` called payments the biggest gap and first priority. | `marketing-content.ts`, `pricing.tsx`, `backend/routes/api.php`, `docs/plans/` | Are payments in or out of launch scope? If out, Terms, Privacy and pricing copy need legal/client rewording. If in, provider, currency, refunds and entitlement rules are needed. |
| C2 | Paid chat offers: mentors set a price per chat question and per 30-minute call; prices are shown and counted in earnings, but nothing can be charged (`payment_status` never becomes paid). Who may start a chat is undecided. The workbook has no row for paid chat. | `mentor.settings`, booking UI, `MentorEarningsController` | Are chat offers paid at launch? How are they collected, refunded and paid out? Until then are prices informational only? |
| C3 | WhatsApp summaries: workbook marks it 'Not done' (not excluded); tracker #63 is Missing. The app navigation, assistant and flow page link to `/whatsapp-summaries`, which shows static sample groups and summaries to real users. | `AppShell.tsx`, `whatsapp-summaries.tsx` | Is WhatsApp in scope (provider, opt-in, cost)? Should the sample page be hidden until then? |
| C4 | Privacy says users can 'access, export or delete' their data from Settings. There is no data-export feature and account deletion only suspends (#5). | `marketing-content.ts`, #5 | Confirm the promise, or change the text; define deletion and export. |
| C5 | Privacy says data is 'encrypted at rest'. This cannot be verified from the repository (server/database level). | `marketing-content.ts` | Ops to confirm before launch or reword. |
| C6 | Terms/Privacy contact addresses use `talimi.app` (`support@`, `privacy@`); the product domains are `talimi.co`. | `marketing-content.ts` | Confirm the real mailboxes. |
| C7 | Pricing page footer says phone (OTP) verification applies to service providers. The OTP step was removed from the provider wizard in #36. | `i18n.tsx` pricing section | Update the copy (owner decision on wording). |
| C8 | Pricing text mentions '$1 per session over 30 min' and verified-student prices ($25/$20); no billing for these exists. | `i18n.tsx`, plans API | Are these real, current prices? |
| C9 | Terms and Privacy show 'Last updated {current year}', computed at render time, not a real revision date. | `terms.tsx`, `privacy.tsx` | Provide the real effective dates after legal review. |

## 6A. Latest client clarifications compared with the code (2026-11-16)

Method: the four clarification groups were compared with the client workbook, design brief, `docs/plans/*`, Terms/Privacy text, the 70-feature tracker, and the code (routes in `backend/routes/api.php`, `MentorEarningsController`, `SessionReviewController`, `MessageController`, `AssistantController`, `AdminController`, `SupportReportController`, frontend mentor/session/message screens). No code was changed, no tests were run for this task. "Confirmed" means the behaviour exists and was verified earlier (tracker feature number given); it does not mean the client's whole sentence is satisfied. Payments and paid chat offers are NOT treated as approved for the current phase.

### 6A.1 Requirement trace

| Client clarification | What exists now | Verdict |
|---|---|---|
| **Marketplace** | | |
| Fiverr-like services | One provider profile with two fixed services: chat (price per question) and Zoom (price per 30 min), both priced by the provider (#30, #35). No multiple custom service listings or packages. | Partly confirmed; model unclear (Q4) |
| Airbnb-style availability | Weekly recurring rules, date exceptions (blocked days, custom hours), provider time zone, slot length; students pick a date and slot (#30, #31 Complete). No per-date or per-slot pricing. | Confirmed for availability |
| Providers set prices, dates, booking slots | Prices per service, availability and slots set by the provider (#30, #35; browser verified). | Confirmed |
| Students book sessions | Booking widget, accept/decline/cancel/complete, double-booking protection (#32 Complete). | Confirmed |
| Meeting links shared through internal chat | **Done for manual sharing (G1, 2026-11-16).** The provider opens an accepted session, pastes or confirms a Zoom, Google Meet or other https link and sends it; it appears in the student's chat as a clickable link and becomes the session's link. Nothing is posted automatically and no meeting accounts are created. | Confirmed (G1 verified) |
| Two-way star ratings and written reviews | Student reviews provider after a completed session (#33). Providers cannot rate students. | **Gap G2** (one-way only) |
| Private anonymous feedback to administrators | Not present. Issue reports (#50) are stored with the user id; the admin Feedbacks screen lists session reviews with the student's name. Neither is anonymous. | **Gap G3** |
| Admin reviews complaints and suspends users | Admin users can be set to suspended (login is refused); issue-report triage (#50); forum report moderation that can suspend an author (#28); review moderation. No complaint form against a specific provider or student from a session or chat. | Mostly confirmed; see Q9 |
| **Payments** | | |
| Commission 5% per transaction or 5 ILS fixed, configurable; processor fees additional | Not implemented. The earnings screens apply a fixed 15% fee (`MentorEarningsController::FEE_RATE`) that appears in no client document, in USD. There is no currency setting and no payment provider (checkout returns 503; payments are Excluded, #64). | **Conflict C10, C11; not approved** |
| **Messaging** | | |
| Students and providers communicate directly | Chat between a student and a provider works with authorization, ordering, unread counts and long polling (#34, verified in batch 5). #34 stays Partial because of the next row. | Confirmed (Partial) |
| Providers may contact students when necessary | Controlled by `MESSAGING_RESTRICT_NEW_CONVERSATIONS` (default OFF = anyone may start any chat). ON = students may start a chat with a publicly bookable provider; a provider may write only to a student they already have a session or conversation with. Which rule the client wants is undecided. | Unresolved (Q6) |
| Providers send paid consultation offers in chat; students accept and pay | No offer object, no offer message type, no accept/pay step. Depends on payments. | **Not approved; Gap G4** |
| **AI personal assistant** | | |
| Schedules, assignments, deadlines, goals | Calendar events (title, time, location) and a weekly study goal exist (#56). There is no assignments or deadlines entity. The assistant does not read the student's data. | **Gap G5** |
| Proactive reminders, workload help | No reminder jobs (the scheduler only runs calendar sync and upload clean-up). | **Gap G5** |
| Consent-based wellbeing suggestions | No consent model, no wellbeing content, no policy text. | **Gap G6** |
| Recommend providers by expertise, language, reviews, availability; help book | The provider directory filters exist; the assistant is a how-to-use-Talimi guide with study tips (#48 option tree Complete, #49 free text Partial, live AI unverified) and has no marketplace data or booking actions. | **Gap G7** |

### 6A.2 Genuine gaps (new requirements, none on the 70-feature list)

| Gap | Needs credentials? | Needs unapproved scope? |
|---|---|---|
| G1 Meeting link visible in the chat thread | No | **Done 2026-11-16** (manual share only) |
| G2 Provider-to-student rating and review | No | No, but design questions (Q7) |
| G3 Private anonymous feedback to admins | No | No, but anonymity must be defined (Q8) |
| G4 Paid consultation offers | Payment processor | Yes: payments (Q1) |
| G5 Assignments, deadlines, goals, reminders | AI key only if the assistant reads them | Yes: a new product area (Q11) |
| G6 Wellbeing suggestions | AI key | Yes: sensitive data, consent, legal text (Q11) |
| G7 Assistant recommends and books providers | AI key | Yes (Q11) |
| Commission model and configuration | Payment processor for real money | Yes: payments (Q1, Q2) |

### 6A.3 Conflicts with existing documents and code (continues C1-C9)

| # | Conflict | Where |
|---|---|---|
| C10 | Client: commission is 5% or 5 ILS and configurable. Code: fixed 15%, not configurable, shown as Fee and Net in mentor earnings (and used for the This Month and Pending figures). That rate is invented relative to every client document. | `MentorEarningsController`, mentor earnings screen |
| C11 | Client works in ILS. The product shows USD (`$`) for provider prices, plans and earnings. There is no currency setting. | Frontend dictionaries, pricing page, mentor screens |
| C12 | Payments are Excluded in the client workbook (#64) and untouched by the owner's #35 approval, but the new clarifications 2 and 3 assume payments, commission and paid offers. Terms and Privacy (C1) also assume payments. | Workbook, tracker, clarifications |
| C13 | "Private anonymous feedback" conflicts with issue reports and the Feedbacks screen, which identify the user. The Privacy page says nothing about anonymous feedback. | `SupportReportController`, `AdminController::feedbacks` |
| C14 | "Providers may contact students when necessary" overlaps the open decision on who may start a chat (#34); the existing restricted mode may or may not match. | `MessageController`, `config/services.php` |
| C15 | The AI assistant is documented and tested as a how-to-use help bot (#48, #49). The clarification describes a personal academic assistant with wellbeing suggestions; Privacy lists AI processing as sharing but has no wellbeing or consent text. | `AssistantController`, Privacy text |
| C16 | "Fiverr-like services" suggests several provider-defined services; the data model has two fixed service types per provider. | `MentorProfile`, booking screens |

### 6A.4 Questions for the client (only what the documents do not answer)

1. **Payments in this phase.** Are student payments for sessions, commission, provider payouts and paid consultation offers part of the current development phase or a later one? If now: which payment processor and who owns the account?
2. **Commission.** Which model: 5% or 5 ILS fixed (or both with a rule)? Is it deducted from the provider or added to the student's price? How should processor fees be shown and who bears them? Who configures it (admin screen, global or per provider)? Until decided, should the 15% Fee/Net columns stay visible?
3. **Currency.** ILS only, or several currencies? Should all USD displays change to ILS?
4. **Services model.** One profile with chat and Zoom, or several provider-defined services (title, description, duration, price)? Is price per service, or can it vary by date or slot?
5. **Meeting links.** Post the link automatically in the chat when the provider accepts or changes it? Does the provider paste any link (Zoom, Meet, other) or must the platform create it?
6. **Providers contacting students.** Which cases count as "necessary" (after a booking request, after acceptance, after a complaint, any student)? Any limits on first contact?
7. **Two-way ratings.** What does a provider rate (punctuality, behaviour, preparation), on what scale, public or private, shown where, within what time window, can the other side reply?
8. **Anonymous feedback.** Anonymous to the provider only (administrators still see who wrote it) or anonymous to administrators too? Who may send it (students, providers) and about what (a session, a person, the platform)?
9. **Complaints and suspension.** Is the existing admin suspend plus report triage enough, or is a "report this provider/student" action (from a session or chat) with evidence needed? Should a suspended user be notified, and is there an appeal?
10. **Paid consultation offers.** (Only after question 1.) What does an offer contain (price, duration, description, expiry), who can send one, and what are cancellation and refund rules?
11. **AI assistant phase.** Which of schedules, assignments, deadlines, goals, reminders, workload help, wellbeing suggestions, provider recommendations and booking help belong to this phase? Where do assignments and deadlines come from (manual entry, calendar)? Reminder channels (in-app, email, push)? What consent, disclaimer and escalation text is required for wellbeing suggestions, and who signs off the Privacy update? AI provider and monthly budget?

### 6A.5 Next actionable feature (no new credentials, no unapproved scope)

G1 (meeting link in chat) was the candidate and is now done and verified (2026-11-16).
After G1 nothing in the 70-feature tracker or in G2-G8 can advance without an external input or a client answer: see section 7 for credentials and files, and section 6A.4 for the questions (Q7 unlocks G2, Q8 unlocks G3).
If the owner wants development to continue before answers arrive, the only unblocked items are small and unrelated to the client list: the two issues below.

## 7. Third-party accounts, credentials and assets still required

Full table with owners and status: `audit/remediation/external-requirements-by-feature-2026-11-16.md`. Summary, by features unblocked:

| Needed | Unblocks | Provided? |
|---|---|---|
| Gemini API key (OpenAI optional) with spend cap and approval | #7, #8, #12, #13, #25, #49, #59 | No |
| Google Cloud staging project: OAuth Web client ID/secret, redirect URI, consent screen test user, Calendar and Drive APIs | #4, #60, #39, #41, #61, #62 | No |
| Rotated WebXceed CRM key; SMTP/provider credentials and verified sender domain | #65 | No |
| Windows staging host (or Forge) access, staging MySQL 8, DNS/TLS, approval to enable the worker | #66, #68, migrations | No |
| Reverb app credentials | #34 live realtime | No |
| Official logo/icon files (PNG/SVG), social-share image, launcher icons | #51 | No |
| Native Arabic and Hebrew reviewer | #52 | No |
| Mobile signing (Android keystore, Apple developer account, macOS host) | store builds, iOS | No |
| Owner/ops to deploy and run `talimi:create-test-accounts` on the Windows VPS, then deliver the three passwords privately and share them for verification with `e2e/smoke/verify-test-accounts.mjs` | Real-staging login, role and dashboard verification; client testing | No |

## 8. Current task, next task, priorities

- Current task (2026-11-16): schema bug in the account-release inspection fixed and committed locally (not pushed). Waiting for the owner to deploy or copy the fixed command to the VPS and re-run the read-only inspection of Mentor ID 4; no account change may happen before explicit owner approval.
- Next task: none can proceed without an input. Priorities when inputs arrive: (1) Gemini key, (2) Google Cloud project, (3) client answers Q1-Q11 (Q7, Q8 unlock G2, G3), (4) staging host access and MySQL, (5) official assets, (6) native language review.
- Housekeeping waiting for owner approval: commit/push of batch 6 changes (nothing committed), the CI/CD work still untracked, deletion of the throwaway staging student, whether to hide the static WhatsApp page (C3), copy fixes C7. Also: deploy the new `talimi:create-test-accounts` command to staging, run it on the VPS, decide what to do if `admin@talimi.co` already exists, and confirm that notification e-mails to the real `talimi.co` mailboxes are acceptable.
- Issues found while testing G1 (both fixed 2026-11-16, see section 2): (a) the student chat screen overflowed a phone; (b) accepting a zoom session without a link stored a placeholder `meet.google.com/lookup/talimi-<id>` that the Join buttons opened. No open issues from G1 remain. Not covered: accepting from the provider UI does not ask for a link (providers add it through the G1 share dialog), and old accepted sessions without a real link show 'Meeting link pending' until the provider shares one.
- Rules in force: no commit, push or deployment without approval; no real provider calls from tests; no production or beta connections; never invent credentials, branding or business rules; original database `backend/database/database.sqlite` is never written (hash `73921c45a05bb25a` at last check).

## 9. Task log (newest last)

Columns follow the `AGENTS.md` rule: Task | Changes | Tests | Status | Blockers | Next.

### Earlier history (from repository files; dates are file or commit dates)

| Date | Task | Changes | Tests | Status | Blockers | Next |
|---|---|---|---|---|---|---|
| 2026-08-04 to 2026-08-20 | Phase 1/2 planning | `docs/plans/*`: Laravel integration, mentor marketplace plan, 'still missing' audit | n/a | Planned | Payments listed as biggest gap | Remediation |
| 2026-11-05 | Remediation batches 1-3 and infra hardening | Reports `development-verification-2026-11-05.md`, `-batch2`, `-batch3`, `infra-*` | See those reports | Done | MySQL/live providers unverified | Batch 4 |
| 2026-11-06 | Batch 4 | `development-verification-batch4-2026-11-06.md`, `ai-provider-contract-batch4.md`, first tracker `feature-status-2026-11-06.csv` | See report | Done | Live providers | Batch 5 |
| 2026-11-10 to 2026-11-13 | Batch 5 (8 parallel agents, integration, QA) | 141 files, +11,442/-258; five additive migrations; security fixes; tracker `feature-status-2026-11-11.csv`; staging pack in `audit/remediation/staging/` | 779/779 backend, 472 browser pass / 0 fail / 1 skip, tsc 0, lint 0 errors | Committed `d2ccf63`; now on origin | 15 features Needs Live Test; client decisions | Staging |
| 2026-11-13 | CI/CD and release hardening by other contributors | Workflows, deploy scripts, security headers, fallbacks pushed to `origin/staging`; some CI/CD files still untracked locally | Not re-verified here | In progress by owner | Production not configured | Keep preserved |

### Batch 6 (2026-11-16)

| Task | Changes | Tests | Status | Blockers | Next |
|---|---|---|---|---|---|
| #55 dashboard overflow | `min-w-0` on dashboard grid items; new spec | `b5-dashboard-overflow` 12/12; tsc 0; eslint 0 | Complete | None | #51 |
| #51 branding | `/app-icons` image fallback; new spec | `b5-branding` 4/4 | Partial | Official logo/icon files | #52 |
| #52 languages | Admin/mentor leftovers translated (queue message, chart months, plan badge, toast label) | `b5-admin-mentor-i18n` 4/4, `b5-admin-access-lang` 6/6 | Partial | Native review | #36 |
| #36 mentor onboarding | Removed Transcript/CV/OTP, certificate step merged (5 steps), accepted file types aligned with API | wizard 5/5, flow-guest 2/2, marketplace 8/8, parity 5/5 | Complete | None | #69 |
| #69 frontend unit tests | `unit-frontend-lib.spec.ts`; restored a displaced comment in `i18n-app.ts` | 24/24 | Complete | Logic-level only; no component tests | #68 |
| #68 queue worker | Config review, tracker note | `QueueAndRealtimeConfigTest` 7/7 | Needs Live Test | Windows staging host absent; approval to install tasks | #16 |
| #16 video to MP3 | Spec only (no code change) | `b5-video-to-mp3` 5/5, real ffmpeg.wasm | Complete | Needs CDN at runtime; 65 MB branch not exercised | #47 |
| #47 native Android | `TALIMI_CAP_ENV=staging` override in `capacitor.config.ts`; scratch build | Manual emulator run (not an automated suite) | Complete (Android only) | iOS/physical/cutout untested | #35 |
| #35 mentor dashboard + earnings | Real data on `/mentor`; Available/Lifetime hidden; Withdraw/Export disabled; new spec and test helper | `b5-mentor-dashboard` 6/6; parity 5/5; AR/HE scan 2/2; tsc 0; eslint 0 | Complete | Balance/lifetime need a payments decision | External requirements |
| External requirements map | `audit/remediation/external-requirements-by-feature-2026-11-16.md` | n/a (document) | Done | Inputs listed there | This file |
| Progress memory | This file; `AGENTS.md` rule | n/a (documents) | Done | Latest client message not available; conflicts C1-C9 need answers | Wait for inputs |
| CI/CD finalize + local commit (2026-11-16) | Reviewed all CI/CD workflows, Windows scripts, security docs and the composer.lock update; fixed an invalid-YAML control character in `_deploy-staging.yml`; added `.gitattributes` (`*.sh` LF); one local commit of the CI/CD scope only | See section 4 (parse checks, lint, composer audit, PHPUnit 793/793). No workflow/Windows script has run live | Prepared, NOT operational | Security gate NO-GO (B1/B2/B4/B9/B10), CPA owner decision | Owner approves push; then the section 4 deployment steps |
| Client clarifications review | Section 6A added: requirement trace, gaps G1-G7, conflicts C10-C16, eleven client questions, next candidate G1. No tracker status changed | None run (document-only task; findings come from reading the code and documents) | Done | Questions 1-11; payments and paid offers not approved | Owner decision on G1 or inputs in section 7 |
| G1 meeting link in chat | Backend: `POST /sessions/{id}/share-link` (provider-only, accepted sessions, https only, rejects the placeholder link, posts one message in the provider-student conversation, updates the session link, queues calendar sync). Frontend: Share link button and dialog on `/mentor/sessions`, clickable http(s) links in chat messages, EN/AR/HE keys. Recorded in `client-requested-items-2026-11-16.csv`, not in the 70-feature tracker | PHPUnit `SessionShareLinkTest` 10/10, `SessionB4Test` and share tests 35/35, `AuthAndAdminAccessTest` 11/11; e2e `b5-meeting-link-chat` 4/4 and existing session/chat specs 11/11; tsc 0; eslint 0 | Done (verified) | Client to confirm pasted-link behaviour (Q5); two unrelated issues noted in section 8 | Wait for inputs |
| Fix fake meeting link | `MentorSession` accessor treats the old placeholder as no link; `SessionController` stops inventing links and accepts https only; 'Meeting link pending' state on student sessions, provider sessions and dashboard; EN/AR/HE keys | PHPUnit 85/85; e2e meeting-link + mentor-sessions + flow-booking 16/16; tsc 0; eslint 0 | Done (verified) | None. No Zoom or Google integration was added | Chat overflow |
| Fix student chat mobile overflow | `LiveMessages.tsx` grid `minmax(0,1fr)` and `min-w-0`; new spec `b5-chat-overflow.spec.ts` | `b5-chat-overflow` 9/9; `flow-session-messaging` 6/6; `b5-meeting-link-chat` 4/4; tsc 0; eslint 0 | Done (verified) | No attachment feature exists to test | Wait for inputs |
| Client test accounts (student, provider, admin) | `talimi:create-test-accounts` finalised: plan-first behaviour (dry run lists every existing account/conflict; nothing is created on a conflict or when some exist unless `--skip-existing`; existing admin never overwritten or reset), `verify-test-accounts.mjs` (`VERIFY_ROLES`), runbook; committed as `6874a48` on `staging` (later pushed by someone else); unrelated Batch 6/G1 changes left uncommitted | `CreateTestAccountsTest` 8/8; earlier local end-to-end verification script 20/20; dry run on a copy of the local DB reports the seeded admin | Committed (`6874a48`, now on origin/staging); real staging NOT verified, no real account created | Push/deploy approval; owner runs the command on the VPS; seeded `admin@talimi.co` decision; mail notifications reach real mailboxes if mail is configured | Owner runs it, then verify with the script |
| Release `admin@talimi.co` from Mentor ID 4 | New `talimi:release-account-email` (report by default, approval phrase, disposable checks, reversible archive address, `--restore`), shared staging guard; runbook section 8 with VPS commands and rollback | `ReleaseAccountEmailTest` + `CreateTestAccountsTest` 17/17; report format run on a scratch DB copy | Prepared, uncommitted; nothing run on staging, ID 4 not inspected | Owner approval; VPS run; ID 4 must be confirmed disposable by the owner after reading the report | Owner inspects ID 4, approves, then release, create, verify |
| Post-push verification of the account commands | Read the `Staging Deploy` runs with `gh`; compared the pushed commit with the local one; traced the cause in the workflow files; no file changed except this entry | `gh run list` and `gh api`: run `43869677272` and the four earlier staging runs `startup_failure`, 0 jobs; `git diff ca52101 b20a7b6` empty | Deployment FAILED at workflow startup; command availability on staging and ID 4 eligibility NOT verified | Workflow permissions mismatch (`statuses: read` not granted by the callers); no authorised access to the staging server or database from here | Owner fixes the pipeline or copies the commands to the VPS, runs the read-only report for ID 4, then decides |
| Fix release-command inspection schema bug (real VPS error `Unknown column 'mentor_id' in 'session_reviews'`) | `ReleaseAccountEmail.php`: reviews counted via student side, provider profile and sessions; schema verified first (`REQUIRED_COLUMNS`) and per query; mismatch or failed query stops the command with no plan; evidence-not-proof wording; runbook and progress updated | `ReleaseAccountEmailTest` + `CreateTestAccountsTest` 21/21 (278 assertions, SQLite) | Fixed and committed locally; real VPS re-run NOT done, Mentor ID 4 NOT yet assessed | Fixed command must reach the VPS (push/deploy approval or manual copy; the staging deploy workflow currently fails at startup); no MySQL available here | Owner re-runs the read-only inspection, reads the report, then decides |
| IIS preflight fix (2026-11-16) | Harden-TalimiPool.ps1 rewritten (alias fix, fail-closed code-write check, anonymous identity, validation, rollback, -SelfTest); Setup-Server.ps1 (IIS_IUSRS/IUSR removal, owner, dry-run fix); SECURITY-GATE.md section 9, SERVER-SECURITY.md | Harden -SelfTest 12/12; parse 0 errors (both); Setup-Server dry run safety scan; no VPS run | Prepared, NOT applied | backend/app writable by pool until Setup-Server -Apply is approved and run; CPA Users-read remains; NO-GO | Owner approval: Setup-Server -Apply, then Harden -Apply |
| Pre-Apply ACL safety fixes (2026-11-16) | AclTools.ps1, Restore-TalimiAcl.ps1, Test-AclRollback.ps1 (new); Setup-Server.ps1 rewritten; Harden -AnonymousOnly; corrected rollback commands; SECURITY-GATE section 10 | Test-AclRollback 19 pass / 2 SKIP; Harden -SelfTest 12/12; parse 0 errors (13 scripts); Setup-Server dry-run checks | Prepared, NOT applied | Native icacls /restore and owner-write unproven (need Administrator on the VPS); CPA Users-read remains; NO-GO | Owner approval: Harden -AnonymousOnly, then Setup-Server -Apply, then Harden -Apply |

| Static-file health check fix (2026-11-16) | Harden-TalimiPool.ps1: safe allow-listed asset selection, dedicated backend/public/talimi-health.txt with exact-content check, preflight fails closed if none | Harden -SelfTest 17 pass; Test-AclRollback pass (2 SKIP); parse 0 errors; lint ok | Prepared, not re-run on the VPS | health file must exist on the VPS (deploy or create); CPA Users-read remains; NO-GO | Owner approves re-running Harden -AnonymousOnly on the VPS |