# Staging GO / NO-GO (batch 5, 2026-11-13)

**Decision for the owner. Nothing here has been deployed or run against any server.**

| Target | Verdict |
|---|---|
| **Deploy to a staging environment** (non-production, test accounts, to run the live checks) | **CONDITIONAL GO**: go once the preconditions in section 3 are met |
| **Production** (real students, real money, real mail) | **NO-GO** until the staging live checks in section 4 pass |

## 1. Why staging is a GO (evidence, all EXECUTED locally)
- Backend: **779 of 779** PHPUnit tests pass (4039 assertions, 0 skipped).
- Frontend: `tsc` 0 errors, `eslint` 0 errors (11 known warnings), production build passes.
- Browser regression on the final merged code (Chromium, disposable database, local stubs): **472 passed, 0 failed, 1 deliberately skipped**, across all 45 spec files (125 + 253 + 94 in three runs).
- Permission matrix over every registered route (guest, student, mentor, admin): no 5xx and no wrong 401/403.
- Cross-user tests in every module; provider-plan gating, admin middleware, JSON 401s, CORS, payment-webhook defaults (off unless a secret is set), fake payments (never in production) all still pass.
- Security fixes this batch: Google sign-in account takeover (email_verified), Drive query injection, blog stored XSS, weak seeded demo/admin accounts in production, login brute force, security headers.
- Migrations verified up, down and up on disposable SQLite copies, with rows kept.
- Read-only smoke script passes 16 of 16 against local servers.

## 2. Why production is a NO-GO (nothing below can be proven from this repository)
1. **No live provider has ever been called.** Gemini, OpenAI, Google OAuth/Drive/Calendar and the CRM email are verified against mocks and stubs only. 15 of the 68 in-scope features are "Needs Live Test".
2. **MySQL is unverified.** Production uses MySQL 8; every test ran on SQLite. Five migrations, the double-booking unique index and its row lock, and the foreign-key change on `lectures.course_id` have not run on MySQL.
3. **The WebXceed key is still in git history** and must be rotated by its owner.
4. **Password reset needs a real mail transport** (it uses Laravel Mail, not the CRM); the default `log` mailer would write reset tokens to the log files.
5. **The production worker, scheduler and Reverb setup are unverified** (Forge daemon `queue:work --timeout=1800`, hourly/15-minute scheduler cron, `REVERB_ALLOWED_ORIGINS`).
6. **Client decisions are open** (flags default OFF): monthly 120-minute rule, who may start a chat, Ask-AI cost cap, account deletion, Drive import.

## 3. Preconditions before deploying to staging (owner approval needed for each)
1. Back up the staging database. Never run `migrate:fresh`, `migrate:reset` or `db:wipe`.
2. Environment (see `environment-checklist.md`, which covers all 223 keys): `APP_ENV=production`-like values with `APP_DEBUG=false`; `FRONTEND_URL` and `CORS_ALLOWED_ORIGINS` set to the staging frontend; a real `MAIL_MAILER`; `TALIMI_EMAIL_API_KEY` set **only after rotation**; `GEMINI_API_KEY`/`OPENAI_API_KEY` and `GOOGLE_*` only for the live checks; `REVERB_ALLOWED_ORIGINS`; `ADMIN_SEED_PASSWORD` if seeding the admin; `PAYMENTS_FAKE` unset.
3. Run the five pending migrations (`deployment-instructions.md` section 3, in the listed order) and confirm with `php artisan migrate:status`.
4. Start the queue worker and scheduler as documented; do not rely on `php artisan serve`.
5. Run `e2e/smoke/staging-smoke.mjs` against the staging URLs with `SMOKE_EXPECT_PRODUCTION=1`.

## 4. Exit criteria for production (all on staging)
- Smoke script passes; the Google checklist (calendar, Drive, sign-in) passes with a real test account.
- One lecture goes recording -> transcript -> summary -> questions with the real AI provider and a spending limit set.
- One CRM email and one password-reset email are delivered.
- The `slot_lock` booking test passes on MySQL (two near-simultaneous bookings of one slot give one booking), and deleting a course keeps its lectures.
- The client has decided the open flags, or accepted the OFF defaults.

## 5. Known gaps that do NOT block staging
Admin list screens load a fixed 200 rows; the mentor wizard's Transcript/CV/OTP are not enforced; 5 px dashboard overflow at 390 px in one journey; Arabic and Hebrew wording needs native review; the mobile app still loads the beta site (a release-flavor diff is proposed, not applied).
