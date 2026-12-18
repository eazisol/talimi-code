# Consolidated staging release - 2026-12-11 (owner performs commit, push and deployment)

Status: **prepared for owner approval. Nothing here was deployed, pushed or activated by the author.** No production or CPA change.
Scope: staging only (`C:\Talimi-Staging`, `https://api-staging.talimi.co`, Vercel project `talimi-staging`). The Windows VPS procedure itself is
`docs/release/ACTIVATION-RUNBOOK.md` and `deploy/windows/*`; this file only lists what is new in this release.

## 1. QA basis (read this first)

Final QA is **the previous full regression plus targeted re-testing. It is not a new clean full regression.** A clean combined run was started twice
and could not finish: the first was killed by a machine sleep/logoff (API exit code 3221226091 after 8 passing tests), the second was stopped by the owner's
instruction after 8 passing tests. Both partial logs are kept (`final-full-aborted-sleep.log`, `final-full2.log` in the session scratchpad); neither is counted.

| Evidence | Result |
|---|---|
| Full backend suite (`php artisan test`, 2026-12-10) | 1547 tests: **1531 passed, 16 skipped, 0 failed**, 11423 assertions |
| Skipped | 16 = `RealFfmpegMediaTest` (needs `TALIMI_TEST_FFMPEG_DIR`). The earlier 16/16 real-FFmpeg pass is from the 2026-12-08 record; it was NOT re-run in this closure |
| Full Playwright run (`node e2e/run-all.mjs`, 2026-12-10, 263.6 min) | 778 passed, 23 failed, 2 skipped, 0 flaky |
| The 23 failures | all analysed and fixed (see section 2), then re-run serially: 101 passed / 1 failed (budget, fixed) / the last one passed alone (2.5 min) |
| Hebrew 768 px chat | 9/10 before the fix (1 failure traced), **10/10 after** |
| Targeted run of files touched after the full run | 113 passed / 2 failed. The 2 (`cd-messaging-offers` ar/he booking card count) passed 14/14 afterwards: **intermittent, unconfirmed, not fixed** (no trace was kept for the failing run) |
| `tsc --noEmit`, production build | clean. eslint: only CRLF/prettier formatting and react-refresh warnings, no semantic error |
| Live provider, deployment, MySQL | **not done** (Phase 2 / 3) |

## 2. Defects found and fixed in this closure

- English date order setting made times 24-hour (calendar showed "12:00" not "12:00 PM") -> `dateLocale()` unchanged, new `dateOnlyLocale()` for date-only text.
- Sign-up: a major chosen from the built-in fallback list could be missing from the real institution; the account was created and onboarding then refused it.
  Now asked again before any account is created (EN/AR/HE text).
- Hebrew chat at 768 px (intermittent): the test left the first user's page polling against the single-threaded `php artisan serve`; the second user's list request
  waited more than 15 s (traced: 2-8 s per trivial call, `/conversations` pending). Test now closes each user's browser when done. **Product note:** the student page
  sends about 3 requests per 2-second cycle; not changed (new scope). Real servers (IIS/FPM) have several workers.
- Specs only (product correct): profession must come from the admin list, price assertions compare with `/plans`, registration helper waits out the real 30/min
  `Retry-After`, `/study/stats` waits out a 429, field-status phone test budget scales with the provider count.

## 3. Changed files

Exact list: `git diff --name-status c087878 66930b3` (192 files: 82 added, 110 modified; +11,192 / -1,021 lines). Areas: Platform Settings framework
(`backend/app/Settings/*`, `config/platform.php`, `/admin/settings`), financial rules and refund calculator, plans management, dynamic onboarding forms/professions,
institutions, chat-meeting ratings, WhatsApp/communication settings, site content, localization, chunked transcription (FFmpeg), AR/HE text, e2e specs.

## 4. Database migrations (10, additive; run in this order)

1. `2026_12_08_100000_create_lecture_transcript_chunks`
2. `2026_12_10_100000_create_platform_settings`
3. `2026_12_10_100100_chat_offers_pricing_snapshot`
4. `2026_12_10_100200_provider_sensitive_preference_consent`
5. `2026_12_10_100250_plans_code_to_string` (**alters `plans.code` to varchar(40)**: rehearse on MySQL)
6. `2026_12_10_100300_plan_management_fields`
7. `2026_12_10_100400_free_plan_document_fair_use`
8. `2026_12_10_100500_institution_management`
9. `2026_12_10_100600_onboarding_forms_and_professions` (seeds fields and professions with insert-or-ignore)
10. `2026_12_10_100700_chat_meeting_reviews`

After migrating run once: `php artisan settings:seed` (the command in `app/Console/Commands/SeedPlatformSettings.php`; idempotent) so every setting row exists.

## 5. Environment variables

Backend `.env` (new, all optional; leave empty to keep the safe default):
`FFMPEG_BINARY`, `FFPROBE_BINARY` (absolute paths; empty = recordings over 30 min are refused cleanly, nothing billed), `FFMPEG_TIMEOUT` (900),
`TRANSCRIBE_SINGLE_PASS_MAX_SECONDS` (1800), `TRANSCRIBE_CHUNK_SECONDS` (900, max 1800), `TRANSCRIBE_MAX_CHUNK_ATTEMPTS` (3), `TRANSCRIBE_OVERLAP_SECONDS` (6),
`TRANSCRIBE_MAX_AMBIGUOUS_SUBMISSIONS` (2), `TRANSCRIBE_JOB_BUDGET_SECONDS` (1300), `LECTURE_FREE_MAX_MINUTES` (120).
Frontend (Vercel): `VITE_SITE_URL` (optional, public origin without trailing slash; makes the social image absolute). Existing `VITE_*` values are unchanged.
Business values (VAT, limits, labels, texts) are **not** environment variables: they are Admin > Platform Settings.

## 6. FFmpeg (owner installs manually)

Follow `docs/deployment/FFMPEG_SETUP.md` (portable build, SHA-256 verified before extracting, absolute paths in `.env`, PATH never changed). Smoke test, then:
`TALIMI_TEST_FFMPEG_DIR=<folder> php artisan test tests/Feature/RealFfmpegMediaTest.php` (expects 16 passed). Without FFmpeg nothing breaks: long recordings are refused.

## 7. MySQL rehearsal (before staging, on a disposable copy)

Use `docs/deployment/MYSQL_MIGRATION_REHEARSAL.md` as the method (dump -> restore to `talimi_rehearsal` -> `migrate --pretend` -> `migrate` -> `rollback --step=10` ->
`migrate`) but for all **10** migrations, not only the first. Check: `plans.code` is varchar(40) and existing codes unchanged; row counts of `plans`, `colleges`,
`users`, `ai_requests`, `lectures` before/after; `SHOW CREATE TABLE` for the new tables (InnoDB, utf8mb4). Then run the concurrency and authorization checks of the
AGENTS.md final regression on MySQL. Status today: **not run** (no MySQL on the developer machine).

## 8. Backend deployment (Windows VPS, IIS) - summary

Gate and order are in `docs/release/ACTIVATION-RUNBOOK.md` (Step V, 1, 2 ...). For this release: back up the staging database (`mysqldump`), put the site in the usual
maintenance state, deploy the backend files, `composer install --no-dev`, `php artisan migrate --force`, `php artisan settings:seed`,
`php artisan config:clear` then `config:cache`, restart the queue worker (workers re-read settings before each job), recycle only the `Talimi-Staging` pool,
smoke-test `/api/v1/public-settings` and an admin login. Scheduler stays OFF (owner approval pending). Rollback: restore the dump and the previous release folder.

## 9. Frontend deployment (Vercel `talimi-staging`)

Through the existing staging workflow (`.github/workflows/staging-deploy.yml`), after the backend is healthy. Set `VITE_SITE_URL` if the social image is wanted.
Smoke: `/`, `/pricing`, `/signup` in EN/AR/HE, `/admin/settings`.

## 10. After deployment (Phase 3, not done)

Staging live acceptance, real provider checks (Zoom, Green API, Gemini transcription of a long recording, e-mail), client acceptance, and the external items below.

## 11. External dependencies (not development)

G-1 official brand spellings (client), G-3 native AR/HE review (client), I-4 media approval of screenshots/demo video (client); payment gateway, Zoom/Green API
credentials entered by the owner in Admin > Integrations; FFmpeg install; MySQL rehearsal; Scheduler activation approval.

## 12. Suggested commit message (the owner has already committed everything as `66930b3 test`; use this if the history is rewritten before pushing, which is only allowed while unpushed)

```
feat: admin-manageable business rules, plans/onboarding/institutions management, chat-meeting ratings, long-recording transcription

- Platform Settings framework (versioned, audited, rollback, effective dates) and ~60 registered business settings
- Financial rules: VAT mode, commission base, rounding, FX policy snapshot, refund calculator (no gateway activated)
- Plans, institutions and registration forms/professions managed from Admin; minimum age; sensitive-preference consent
- Chat-meeting ratings, WhatsApp/communication/site-content settings, EN/AR/HE text
- Chunked transcription for recordings over 30 minutes (portable FFmpeg), AI cost accuracy
- Signup guard for majors the chosen institution does not offer; English date order no longer changes the clock cycle
- Tests: DecisionVerificationTest and focused backend/e2e specs; test helpers wait out real API throttling
```

## 13. Verdict

See `docs/TALIMI_PROJECT_PROGRESS.md` (row "Final targeted QA"). Summary: **GO for the consolidated staging deployment (Phase 2), conditional on the owner running the MySQL rehearsal
(section 7) first. NO-GO for any production or live-payment activation.** No known release-blocking defect; one intermittent issue (Hebrew chat at 768 px) is
fixed in the test, evidence 10/10, and the product polling rate is noted, not changed.
