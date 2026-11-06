# Development verification: parallel batch 4

**Date:** 2026-11-06
**Builds on:** batch 1-3 reports in this folder (`development-verification-2026-11-05.md`, `...-batch2-...`, `...-batch3-...`).
**State of the code:** everything from batches 1-4 is **uncommitted** in the main worktree. Nothing was committed, pushed, deployed, or run against production.
**Historical audit files:** not modified. New status file: `feature-status-2026-11-06.csv`.

Evidence labels: **EXECUTED** = run on this machine, result quoted. **MOCKED** = verified against `Http::fake()` or a local stub server, never a real provider. **UNVERIFIED** = not run, with the reason.

---

## 1. Results

| Check | Result | Label |
|---|---|---|
| Backend `php artisan test` (main) | **620 tests, 620 passed, 0 failed, 0 skipped, 3193 assertions** (batch start: 501) | EXECUTED |
| Frontend `tsc --noEmit` | 0 errors | EXECUTED |
| Frontend `eslint .` | 0 errors, 11 warnings (same as the baseline) | EXECUTED |
| Frontend `vite build` | passes | EXECUTED |
| Playwright phase 1 (all non-flow specs, 21 files, Chromium) | 238 passed, 1 failed (a real race, fixed; see 4.1) | EXECUTED |
| Playwright phase 2 (G's 7 cross-module flow files + summaries-filter) | **61 passed, 0 failed, 1 skipped** (the skip is deliberate: sync tokens are not implemented by design) | EXECUTED |
| Playwright re-run of every other UI test that creates a course, after the fix | 11 passed, 0 failed | EXECUTED |
| Stub self-check (fake Gemini + fake Google contracts) | 41 of 41 assertions | EXECUTED |
| `eslint e2e` | 0 errors | EXECUTED |

Caveats you should know:
- The browser run was **not one single green run**. Phase 1 had one failure; I fixed it and proved the fix in phase 2 plus the 11-test re-run. Phases 1 and 2 need different stub ports, so they cannot share one backend configuration.
- All browser results use Chromium only, a disposable copy of the database, and local stubs. **No live Gemini, OpenAI, Google, email or payment call was made.**
- The integration worktree passes 620 of 620 backend tests only with a clean `.env`; with the stub variables in `.env`, 32 tests fail because the settings leak into PHPUnit. `phpunit.xml` pins the Gemini/OpenAI base URLs, but the Google ones are not pinned. Keep the stub variables out of the shared `.env`.

---

## 2. What each agent did

### A: recordings and upload pipeline (rows 07, 15, 16, 17)
- **Fixed:** part sizes were unchecked (a client could exceed its declared size); two concurrent "complete" calls could create two lectures (now a per-upload lock gives 409); cancelling an upload left staged parts on the server (client now sends `DELETE`); a running video conversion did not block tab close.
- **Already complete (verified):** chunk/duplicate/out-of-order/resume/abort handling, stale-chunk sweeper, tab-close and logout warnings only while uploading, processing states, retry/recovery, `ProcessLectureJob` idempotency, cross-user authorization on every lecture/upload route.
- **Row 15 (decision-dependent, built OFF):** the code has a per-lecture 120-minute cap and 3 uploads/month, nothing sums minutes. A monthly ledger exists behind `LECTURE_MONTHLY_MINUTES_ENABLED` (default false) and rejection of unknown durations behind `LECTURE_REJECT_UNKNOWN_DURATION` (default false).
- Files: `LectureUploadController`, `LectureIntake`, `config/services.php` (lectures block), `upload-manager.ts`, `record.tsx`; new `RecordingUploadHardeningTest` (13), `recordings-pipeline.spec.ts` (10 browser tests).

### B: AI summaries and study AI (rows 08-13, 59)
- **Fixed:** the "10 per minute" AI throttle shared one bucket with every other API call, so a normal page load made the first Ask-AI click answer "cooling down". It now has its own limiter (`ai-interactive`). Empty AI output was saved as a "ready" summary (now a retryable failure). Gemini safety blocks, OpenAI 503/`content_filter`/refusal were mishandled. Raw provider JSON could reach students as an error message. Quiz output over N or with string indexes. AI error messages were English-only for Arabic/Hebrew users.
- Provider base URLs are now configurable (`GEMINI_BASE_URL`, `OPENAI_BASE_URL`; defaults unchanged). Contract document for the stubs: `ai-provider-contract-batch4.md`.
- **Built OFF (decisions):** `AI_ASK_REQUIRES_SUMMARY`, `AI_DAILY_INTERACTIVE_CALLS=0`.
- **Reported, not changed:** Beautify is client-only; summary tables are flattened by the sanitizer; row 59 is a naming drift (real providers are Gemini and optional OpenAI).
- New tests: `AiProviderResilienceTest` (17), `AiEndpointsAuthorizationTest` (14), `ai-summary.spec.ts` (15 browser tests, EN/AR/HE, mocked provider).

### C: mentor marketplace and onboarding (rows 30, 36, 37, 46)
- **Fixed:** the mentor settings page was a non-working mockup (hard-coded name, Save did nothing); the admin certificate link could never open the file (no auth); admin reject had no reason field; the directory loaded only 24 mentors and filtered in the browser (now API-side filters, search, pagination); the public mentor payload showed the wrong avatar; demo mentors were hidden locally (isolated seeder, local/testing only, no code bypass).
- Provider-plan gating verified and **not weakened**. No migrations.
- New `MentorMarketplaceB4Test` (11), `mentors-marketplace.spec.ts` (8 browser tests).

### D: bookings, sessions and messaging (rows 31-35)
- **Fixed:** the old unique index on (mentor, time) also counted cancelled bookings, so a freed slot could not be re-booked. New `slot_lock` holds the slot only while a booking is pending/upcoming. There was no transition validation (a completed session could be cancelled); invalid transitions now return 422. Re-submitting a review undid admin moderation. Admin review changes did not recalculate ratings. Earnings counted cancelled/declined/pending sessions. Messages ordered by `created_at` tied within a second (now by id) and gained paging.
- **Correction I made during integration:** D had switched on the audit's messaging restriction. That is an unapproved rule, so it is now behind `MESSAGING_RESTRICT_NEW_CONVERSATIONS` (default false = today's open behaviour); cross-user access to existing conversations is still enforced.
- **Regression I fixed:** D put the state check before the role check, so a student's "complete" on a pending session returned 422 instead of 403. Authorization now comes first; a new test proves it (and fails on the old order).
- Migration `2026_11_06_130000_add_slot_lock_to_mentor_sessions` (see section 5).
- New `SessionB4Test` (25), `sessions-b4.spec.ts` (9 browser tests).

### E: community and moderation (rows 27-29)
- **Fixed:** group reports lived only in browser memory and never reached admins (now `POST /forum/reports`, persisted, in the admin queue); reports accepted nonexistent/hidden targets (404 now); duplicate open reports; the report endpoint was unthrottled (own bucket); a resolved report could be resolved again (409); admin queue reason labels and forum dialogs were English-only; authors could not edit their threads; the mentor badge ignored approval status; RTL classes.
- **Not built (decisions):** a real community-groups backend (groups stay static demo data), reporter notification, blocking self-reports.
- Migration `2026_11_06_140000_add_target_ref_to_forum_reports_table` (nullable, additive). New `CommunityB4Test` (11), 6 browser tests.

### F: calendar and timezone (rows 38-41, 61)
- **Fixed:** the week grid was hidden unless Google was connected; the week started Monday (now Sunday-Saturday); the grid showed Sunday twice in the DST week of 25 Oct 2026; multi-day events were drawn on one day only; overlapping events stacked; events sent with a non-UTC offset were stored hours off; the Google status showed the Talimi email instead of the Google account; a withheld calendar permission counted as connected; denied consent had no handling; a revoked grant now notifies once.
- Google endpoints configurable (`GOOGLE_API_BASE`, token/revoke/auth URLs).
- Sync design note: it lists a -1/+1 month window each run and never uses sync tokens, so there is no 410 case. No month view exists (the spec says weeks).
- Migration `2026_11_06_150000_add_google_email_to_users_table` (nullable). New `CalendarGoogleB4Test` (18), `CalendarDstB4Test` (10), 21 browser tests.

### G: cross-module E2E and quality (all flows)
- New reusable infrastructure: role helpers (real users elevated through tinker on the disposable DB only), fake Gemini and fake Google servers, flow helpers, and 7 flow specs: recording to AI, mentor application to listing, booking, messaging/review/earnings, forum moderation, calendar and Google, and a route-by-route permission matrix.
- The permission sweep found **no 5xx and no 401/403 mismatches** on any route for guest, student, mentor or admin.
- It surfaced the session 422-vs-403 ordering regression (fixed, above).

### Integration fixes I made
| Problem | Fix | Proof |
|---|---|---|
| Page actions ("New course", "Upload book", "New folder") were hidden on phones, so nothing could be created from a phone | Action shows at the top of the page on phones, in the header on desktop; mounted once via a viewport hook | 3 phone tests that were expected-fail now pass |
| My first version rendered the action twice and broke the course dialog on desktop | Mounted once (see above) | 14 and later 11 tests re-run green |
| New course could appear twice after a background refresh | De-duplicate by id | 3 summaries-filter tests pass |
| Duplicate "Processing" admin nav entry (React key warning) | Removed the duplicate | tsc, lint |
| "Fix and resubmit" linked to a read-only preview | Now links to the settings form | typecheck |
| Student provider-only action returned 422 not 403 | Role check before state check | new PHPUnit test (fails on old order) |
| Tests that assumed English labels or page one of the mentor list | Language-independent selectors; search by name | browser re-runs |
| Stale `test.fail()` markers for bugs that are now fixed | Removed | suites green |

---

## 3. Security and integration evidence (EXECUTED)
- Permission matrix over every registered route: no 5xx, no wrong 401/403 (guest, student, mentor, admin).
- Cross-user tests in every module: lectures/uploads, AI endpoints, mentor profiles and certificates, sessions, messages, reviews, earnings, forum reports, calendar events.
- Provider-plan gating, admin middleware, JSON 401s, CORS, webhook and payment defaults from batches 1-3 still pass.
- A security-warning flag on Agent D's work was reviewed: its delta added only new test files; no existing test was modified or removed.

---

## 4. Bugs found by the final browser runs
### 4.1 Fixed
See the integration table above. The one run failure (a duplicate course card) was a real race, fixed and re-verified.
### 4.2 Not fixed
- `failure_reason` shown to students on a failed lecture is still English text such as "Gemini summarization failed (HTTP 500)".
- `UpdateSummaryRequest` has no size cap on the summary body.
- The summary share URL points at the API path, not a frontend page.
- Mentor timezone strings are not validated when saved (the slot service now tolerates bad ones).
- `POST /sessions/{id}/review` on someone else's session gives 403, a missing one 404 (reveals that the session exists).
- The shell's "Upload"/"New" actions on phones are now reachable, but the mobile layout of those dialogs was only smoke-tested.

---

## 5. Migrations (all additive; none applied to your real database)
Your real database already has the earlier `books.language` migration (applied from your own session). **Pending on it: three batch-4 migrations.** I ran them only on disposable copies.

| Migration | Change | Rollback / deploy note |
|---|---|---|
| `2026_11_06_130000_add_slot_lock_to_mentor_sessions` | Adds nullable `slot_lock`, backfills it for pending/upcoming bookings, adds a unique index on (mentor profile, slot_lock), **drops the old unique index** | `down()` removes the new index and column but does **not** restore the old unique index (it could fail once freed slots were re-booked). Run on MySQL staging first: the row lock used by the booking transaction does nothing on SQLite. |
| `2026_11_06_140000_add_target_ref_to_forum_reports_table` | Nullable `target_ref` + index | `down()` drops them |
| `2026_11_06_150000_add_google_email_to_users_table` | Nullable `google_email` | `down()` drops it |

---

## 6. New configuration (all defaults keep today's behaviour)
Switches that are OFF by default and need a client decision: `LECTURE_MONTHLY_MINUTES_ENABLED`, `LECTURE_REJECT_UNKNOWN_DURATION`, `AI_ASK_REQUIRES_SUMMARY`, `AI_DAILY_INTERACTIVE_CALLS` (0 = off), `MESSAGING_RESTRICT_NEW_CONVERSATIONS`.
Provider endpoints (defaults are the real URLs): `GEMINI_BASE_URL`, `OPENAI_BASE_URL`, `GEMINI_GENERATE_TIMEOUT`, `OPENAI_CHAT_TIMEOUT`, `GOOGLE_API_BASE`, `GOOGLE_OAUTH_TOKEN_URL`, `GOOGLE_OAUTH_REVOKE_URL`, `GOOGLE_OAUTH_AUTH_URL`.
From batch 3: `CORS_ALLOWED_ORIGINS`, `CORS_ALLOWED_ORIGIN_PATTERNS`, `REVERB_ALLOWED_ORIGINS`, `REDIS_QUEUE_RETRY_AFTER`.

---

## 7. Feature matrix (70 rows)
Full table with the reason for each status: `feature-status-2026-11-06.csv`. The historical audit matrix is unchanged.

| Status | Rows | Share of the 68 in-scope rows |
|---|---|---|
| Complete | 27 | 39.7% |
| Partial | 26 | 38.2% |
| Needs Live Test | 14 | 20.6% |
| Missing | 1 (WhatsApp, design-only) | 1.5% |
| Excluded (payments, student levels) | 2 | not counted |

Audit baseline (2026-09): 13 verified complete, 43 partial, 9 not testable, 2 missing, 1 nonfunctional, 2 excluded. These shares are my reading of the evidence; **"Needs Live Test" is not a pass**: those rows are built and verified only against mocks or stubs.

Rows in this batch: 7 Needs Live Test; 8 Needs Live Test; 9 Complete; 10 Partial; 11 Partial; 12 Needs Live Test; 13 Needs Live Test; 15 Partial; 16 Needs Live Test; 17 Complete; 27 Complete; 28 Complete; 29 Complete; 30 Partial; 31 Complete; 32 Partial; 33 Partial; 34 Partial; 35 Partial; 36 Partial; 37 Complete; 38 Complete; 39 Needs Live Test; 40 Complete; 41 Needs Live Test; 46 Complete; 59 Needs Live Test; 61 Needs Live Test.

---

## 8. External blockers and client decisions
**Live verification needed (cannot be done from here):**
1. Gemini/OpenAI: staging checklist in `ai-provider-contract-batch4.md` section 6.
2. Google Calendar/OAuth: staging checklist in `live-verification-google-calendar-checklist.md` (the flow is mocked only so far).
3. Real email: WebXceed key rotation, a real `MAIL_MAILER`, and `FRONTEND_URL`.
4. Production worker, queue retry settings and Reverb origins (`infra-hardening-batch2-2026-11-05.md`).
5. MySQL staging run for the `slot_lock` migration and concurrent booking.
6. Real ffmpeg video conversion (loads from a CDN; vendor the core if the production CSP is strict).

**Client decisions:**
- Monthly 120-minute allowance (row 15) and unknown-duration handling.
- Who may start a message thread (row 34).
- Whether Ask AI must require a summary, and a daily AI call cap.
- Summary tables (allow table tags?) and whether Beautify needs an AI path.
- A real community groups backend; whether reporters are notified; self-reporting.
- Whether approving a mentor requires an uploaded certificate; admin notification of applications.
- Month view for the calendar; per-user timezones.
- Cancellation windows, refunds, session pricing and payouts (all out of scope).
- Carried over: token revocation on password reset, rich-text allowlist, and dropping the wildcard `*.lovable.app` CORS patterns in production.
- Arabic and Hebrew text written by the agents needs a native-speaker review.

---

## 9. Recommended next batch
1. **Staging live verification** (one coordinated pass, needs credentials): Gemini transcription and summary on one short lecture, Google OAuth + two-way sync with one test account, one CRM email, MySQL migration and concurrent-booking test.
2. **Decide and enable the OFF-by-default switches** you approve, with tests for the chosen rules.
3. **Unfixed small bugs** from section 4.2, plus translating lecture failure reasons.
4. **Native review** of Arabic/Hebrew strings.
5. Optional: frontend unit-test setup, so rows such as 69 can move past Partial.

---

## 10. Process notes
- Seven agents ran in isolated worktrees, each with its own `vendor` copy and a disposable database. Six were cut off once by an API usage limit and resumed.
- Merging used a three-way merge of each agent's files against a baseline snapshot, so shared files (`services.php`, `routes/api.php`, `AppShell.tsx`, `i18n-app.ts`, `phpunit.xml`) were combined without overwriting anyone's work. `i18n-app.ts` needed one manual combine.
- Your database file changed during this batch because **your own** dev servers (ports 8000 and 8080) were running and `php artisan migrate` was applied for `books.language` from your session. I never wrote to it; agents only used copies.
- A stray lock file from a stopped task briefly blocked my own temp index in the backup folder; it was in my backup folder only and was removed.
- Backups: `C:\Eazisols\talimi-batch4-backup-2026-11-06\` (main before and after, every agent delta, final main patch, test logs).
