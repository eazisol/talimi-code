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
- Not re-run in batch 6: the full backend suite and the full browser regression. Backend files were not changed in batch 6.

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

## 4. Staging, CI/CD and deployment

- Branches: local `staging` equals `origin/staging` (`de056fd`, 2026-11-13). `main` and `staging` on origin both contain batch 5 (`d2ccf63`). Other contributors pushed hardening commits on 2026-11-13 (CORS caching, security headers, 404 for non-numeric ids, logo/plan fallbacks, release scripts, AGENTS.md/README edits).
- Uncommitted local work (not pushed): batch 6 source/test/tracker changes (see section 2), `mobile/capacitor.config.ts` (staging override via `TALIMI_CAP_ENV=staging`; default still the beta site), `audit/remediation/external-requirements-by-feature-2026-11-16.md`, and the pre-existing untracked CI/CD work (`.github/`, `deploy/`, `docs/release/`) plus modified `.gitignore`, `backend/composer.lock`, `frontend/vercel.json`. All of it must be preserved. Nothing here was committed, pushed or deployed by batch 6.
- CI/CD files (`.github/workflows`): `checks.yml` (pull requests to staging/main; focused checks), `staging-deploy.yml` (every push to `staging`: checks, migration gate, deploy backend then frontend, live verification, release record), `staging-rollback.yml` (code-only), `_deploy-staging.yml` (reusable: guard, backend artifact, wait for server, Vercel, verify, finalize), `full-regression.yml` (weekly/on demand; UNVERIFIED in CI), `production-deploy.yml` (NOT ACTIVE; fails closed; no production domains, project, server, database or credentials exist).
- **CI/CD implementation status (2026-11-16): PREPARED, NOT OPERATIONAL. Nothing in it has run live.** Design: GitHub-hosted runners build and test; the Windows VPS has NO self-hosted runner and PULLS a run artifact through the admin-owned `C:\Talimi-Admin\Invoke-PullDeploy.ps1` (provenance checks: staging branch, allowed actor, run-bound artifact digest, CI jobs succeeded, SHA live check). Repository path in all files: `eazisol/talimi-code`. Server paths: `C:\Talimi-Staging`, `C:\Talimi-Admin`. Details: `docs/release/RELEASE.md`, `SERVER-SECURITY.md`, `SECURITY-GATE.md`.
- Server scripts (`deploy/windows/`): `Setup-Server.ps1` (dry run by default; `-Apply` NOT approved), `Harden-TalimiPool.ps1` (dry run by default; sets `manualGroupMembership=true` on the Talimi pool only; NOT approved to apply), `Audit-Isolation.ps1` (read-only), `Deploy-Backend.ps1`, `Invoke-PullDeploy.ps1`, `Recycle-Staging-Pool.ps1`, `Install-BackgroundServices.ps1`, `Run-QueueWorker/Scheduler/Reverb.ps1`. Tasks register disabled. All run only on the VPS; none has run there.
- Verified for the CI/CD commit (evidence): 10 `.ps1` files parse with 0 errors (PowerShell parser); 6 workflow YAML files parse (js-yaml) after fixing a stray control character in `_deploy-staging.yml` that had made it invalid; `node --check deploy/scripts/post-deploy-verify.mjs` ok; `deploy/scripts/lint-migrations.sh` exit 0 (no forbidden DB commands); `composer validate` ok; `composer audit --no-dev --locked` no advisories; backend `php artisan test` 793/793 (4113 assertions) on the working tree (includes other uncommitted batch work); no `self-hosted` runner references; no old repository path in code; no secrets in the new files. `post-deploy-verify.mjs` earlier ran read-only against live staging: 7 passed, 0 failed, 1 known-open (`/study/due`). Audit-Isolation was exercised only on a temp folder; the Windows scripts, Actions workflows and the Vercel prebuilt flow have NOT run.
- `backend/composer.lock`: security update (laravel/framework 13.26.1 to 13.42.0, brick/math 0.18 to 1.0.0, symfony, flysystem, commonmark, phpseclib and others) to clear a critical framework advisory; `composer.json` unchanged. Passing suite above.
- **Security blockers (see `docs/release/SECURITY-GATE.md`):** (B1/B2) GitHub Free private repo: no branch protection, environment protection not provable, secrets readable by anyone with write access; (B9/B4) CPA folder grants `BUILTIN\IIS_IUSRS` Full control and `Users` read, so Talimi PHP can read (and with the default pool token, write) CPA files; needs the CPA owner's ACL correction or a separate VM; (B10) real pool settings/effective access not yet measured; (B6) artifact `digest` unproven; (B7) nothing executed end-to-end. Verdict NO-GO.
- **Remaining deployment steps (all need separate approval):** CPA owner decision; run `Harden-TalimiPool.ps1` dry run and `Audit-Isolation.ps1` on the VPS; GitHub plan decision, repository secrets (`VERCEL_TOKEN`, `VERCEL_ORG_ID`, `VERCEL_PROJECT_ID`) and `DEPLOY_ALLOWED_ACTORS`; `Setup-Server.ps1` dry run review then `-Apply`; server token; `mysqldump` restore test; push the commit; first manual dry-run deploy; then enable `Pull-Deploy`. Production stays off.
- Live staging hosts: `https://staging.talimi.co` (frontend) and `https://api-staging.talimi.co` (API) answered HTTP 200 on 2026-11-16; the staging frontend bundle references only the staging API. A staging-only Android build was run against them; one throwaway student exists there (`e2e-native47-1794820138@example.test`, owner may delete it).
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
| Meeting links shared through internal chat | The provider can add a meeting link when accepting; it shows on the session pages and in the Google Calendar event. It is not posted into the chat. | **Gap G1** |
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
| G1 Meeting link visible in the chat thread | No | No (the client confirmed it) |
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

None of the 24 unfinished tracker features can advance without an external input (see section 3 and section 7).
The best candidate outside the 70-feature list is **G1: show the meeting link in the student-provider chat**. It is confirmed by the client, needs no credentials and no payments, and touches only the existing session and messaging code. Proposed minimal behaviour (to be confirmed with question 5): when a provider accepts a session or changes its meeting link, a message with the link is added to the conversation between that student and provider. It needs the owner's go-ahead because it is new work beyond the tracker. Fallback: wait for inputs listed in section 7.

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

## 8. Current task, next task, priorities

- Current task (2026-11-16): compare the latest client clarifications with the code and documents (section 6A). Documentation only: no code, tests, commit, push or deployment.
- Next task: propose G1 (meeting link in chat, section 6A.5) for the owner's approval; otherwise no feature can advance without an external input. Start with whichever input arrives first, in this order: (1) Gemini key, (2) Google Cloud project, (3) client decisions including conflicts C1-C3, (4) staging host access and MySQL, (5) official assets, (6) native language review.
- Housekeeping waiting for owner approval: commit/push of batch 6 changes (nothing committed), the CI/CD work still untracked, deletion of the throwaway staging student, whether to hide the static WhatsApp page (C3), copy fixes C7.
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

