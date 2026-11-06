# Development verification: parallel batch 2

**Date:** 2026-11-05
**Builds on:** `development-verification-2026-11-05.md` (batch 1) and `infra-verification-2026-11-05.md`.
**State of the code:** all batch 1 and batch 2 changes are **uncommitted** in the main worktree. Nothing was committed, pushed or deployed.
**Historical audit files:** not modified.

Evidence labels: **EXECUTED** means it was run on this machine and the result is quoted. **UNVERIFIED** means it was not run, with the reason.

---

## 1. Results at a glance

| Check | Batch 2 start | Batch 2 end | Label |
|---|---|---|---|
| Backend `php artisan test` (main worktree) | 413 tests, 413 passed | **478 tests, 478 passed, 0 failed, 0 skipped, 2336 assertions** | EXECUTED |
| Security and regression suites (CrossUserOwnership, AuthAndAdminAccess, BookLanguage, BookCourseOwnership, PaymentSecurity, PasswordReset, LectureFailureRecovery, QueueAndRealtimeConfig) | n/a | 97 passed / 97 | EXECUTED |
| Frontend `tsc --noEmit` | 0 errors | 0 errors | EXECUTED |
| Frontend `eslint .` | 0 errors, 11 warnings | 0 errors, 11 warnings (unchanged) | EXECUTED |
| Frontend `vite build` | pass | pass | EXECUTED |
| Playwright, full suite, integrated code (Chromium) | n/a | **23 passed, 0 failed, 0 skipped** (2 of the 23 are deliberate known-bug tests, see §4) | EXECUTED |
| Playwright, mobile spec re-run after adding the language-switcher test | n/a | 5 passed / 5 | EXECUTED |
| Live API probes against the migrated database copy | n/a | 12 of 12 matched the expected status | EXECUTED |
| `eslint e2e` | n/a | 0 errors | EXECUTED |

The new tests account for the whole increase: +19 CrossUserOwnership, +11 AuthAndAdminAccess, +13 infrastructure (7 config, 6 recovery), +22 books (19 BookLanguage, net +3 in BookCourseOwnership) = +65.

The browser suite and live probes ran in an isolated worktree built from main's exact state. It used its own copy of the database, with the new migration applied to that copy only. **Your local database was not touched** (its hash matches the pre-batch backup). The migration `2026_11_05_000001_add_language_to_books_table` is still **pending on your real database**; run `php artisan migrate` when you choose to.

---

## 2. Changes by workstream

### Agent G: cross-user data security
The same owner-scoped rule used for books in batch 1 (`['nullable','integer', Rule::exists(...)->where('user_id', auth id)]`) now protects the other four endpoints. A foreign id and a non-existent id return the same 422, so nothing leaks.

| File | Fields now scoped to the caller |
|---|---|
| `StoreLectureRequest` (POST /lectures) | `course_id`, `book_id` |
| `LectureUploadController::complete` (chunked upload) | `course_id`, `book_id` |
| `StoreFlashcardDeckRequest` (deck create and update) | `course_id`, `lecture_id` (archived lectures excluded) |
| `MoveSummaryRequest` (summary move) | `course_id`, `folder_id` |

- A sweep of every other user-supplied id found them already owner-scoped or pointing at shared lookup tables (plans, colleges, majors).
- New `CrossUserOwnershipTest`: 19 tests covering foreign, non-existent, own and unauthenticated cases, and checking nothing is created or stored on rejection.
- **Revert check:** putting the old rules back made 10 of these tests fail, so they do catch the bug.

### Agent H: authentication and admin security (AUD-P2-023, AUD-P2-025)
- `bootstrap/app.php`: guests get no redirect on `api/*`, so they get a JSON 401. Before, a request without an `Accept` header returned a 500 ("Route [login] not defined").
- New `EnsureUserIsAdmin` middleware, registered as `admin` and ordered before route-model binding. It is applied to all **53** `/admin/*` routes. Its 403 body is identical to the controllers' existing one, and the controller checks stay as a second layer.
- New `AuthAndAdminAccessTest`: 11 tests, including a data-driven sweep that fails if any future `/admin` route lacks the middleware.
- I re-checked on the merged main: 53 of 53 admin routes carry `EnsureUserIsAdmin`.
- **Before and after:** a guest with no `Accept` header got HTTP 500 on `/auth/me`, `/courses` and `/admin/stats`. After the change, all three return 401 JSON.

### Agent I: infrastructure hardening
Full details and the production checklist are in `infra-hardening-batch2-2026-11-05.md`.
- `config/queue.php`: redis and beanstalkd `retry_after` default raised from 90 to 2000 (still overridable by env), so it exceeds the 1800 s lecture timeout.
- `ProcessLectureJob`: `$failOnTimeout = true` and a readable timeout message. Before, a timed-out lecture stayed stuck in `Transcribing` with no notification until someone retried it by hand. Now it ends as `Failed`, the owner is notified, and retry is available at once.
- Upload usage is counted only once, at intake, so retries cannot double-charge.
- `config/reverb.php`: allowed origins read from `REVERB_ALLOWED_ORIGINS`. The default stays `*`, so nothing changes until you set it.
- `.env.example`: Reverb port corrected from 8080 to 8081.
- Tests: `QueueAndRealtimeConfigTest` (7) and `LectureFailureRecoveryTest` (6). Turning `failOnTimeout` off again made the timeout tests fail.
- **Not changed, by design:** the `dispatchAfterResponse` rescue path, CORS, `APP_DEBUG` defaults, Capacitor, and the synchronous AI timeouts.

### Agent J: browser and end-to-end tests
New reusable suite in `e2e/` (see `e2e/README.md`). It adds no dependency: it uses the Playwright copy already in the local npm cache. Base URLs are configurable (`E2E_BASE_URL`, `E2E_API_URL`).
- Seven specs cover login/logout and guest gates, forgot/reset password (reset link read from the log mailer), book upload and course ownership, the Summaries course/folder filter, the checkout unavailable state, mobile and RTL, and error states.
- I extended `mobile-rtl.spec.ts`. The earlier check for the phone language switcher only recorded a value and looked for a stale label, so it could not fail. It is now a real test that opens the menu, switches to Arabic, and checks `dir=rtl`, a 40 px minimum touch target, no horizontal overflow, and that the locale is saved to the profile.

### Agent K: books language, "Other" free text (feature row 21)
- New nullable `books.language` column (string, 64), modelled on how lectures store language: a known code, or the name the student typed after choosing "Other". "auto" and empty are stored as null.
- Validation reuses the lecture rule. The bare value `other` is rejected with a clear message.
- New `PATCH /api/v1/books/{id}` (own books only; 404 for others). It accepts title, author, language and course_id. `course_id` uses the same owner-only rule, so the batch-1 fix is not undone. PUT returns 405.
- `BookResource` returns `language`.
- UI: language picker with an "Other" box in the upload dialog, a language badge on each card, and an edit dialog. Strings were added in EN, AR and HE.
- Tests: `BookLanguageTest` (19) plus four ownership tests replacing the old "no update route" test.

### Agent L: mobile language selector (feature row 53)
- The existing switcher now appears in the app-shell menu on phones, with a label row. The desktop top-bar switcher is unchanged.
- `LanguageSwitcher` gets an optional `label` prop that defaults to the old text, so other pages are unaffected.
- Browser-verified as described under Agent J.

---

## 3. Live API verification (EXECUTED)

Against the merged backend on the migrated database copy, with two freshly registered students:

| # | Request | Expected | Got |
|---|---|---|---|
| 1 | Book upload with the other user's `course_id` | 422 | 422 |
| 2 | Book upload with own course and language "Klingon" | 201, language returned | 201, "Klingon" |
| 3 | PATCH own book, language `ar` | 200 | 200, language now `ar` |
| 4 | PATCH own book to the other user's course | 422 | 422 |
| 5 | Other user PATCHes this book | 404 | 404 |
| 6 | `language=other` with no text | 422 | 422 |
| 7 | Guest GET /courses with no Accept header | 401 | 401 |
| 8 | Student GET /admin/stats | 403 | 403 |
| 9 | Unsigned payment webhook | 404 | 404 |
| 10 | Checkout with payments off | 503 | 503 |
| 11 | Deck create with the other user's course | 422 | 422 |
| 12 | Summary move into the other user's folder | 422 | 422 |

---

## 4. Browser verification (EXECUTED, Chromium, headless)

| Flow | Result | Notes |
|---|---|---|
| 1. Login, logout, protected routes | PASS | Guests see a sign-in gate; logout clears the token and the old token returns 401 |
| 2. Forgot and reset password | PASS | The link points at the frontend; the old password stops working; the link is single use; an unknown email looks identical; bad links show errors |
| 3. Book upload and ownership | PASS | PDF upload works; another user's `course_id` is rejected by API |
| 4. Summaries course and folder filter | PASS | A new course or folder appears without a page reload |
| 5. Checkout with payments off | PASS | "Payments are currently unavailable" shown; no crash |
| 6. Mobile 390x844 and RTL | PASS | No horizontal overflow on six pages; the language switcher works from the menu; Arabic sets `dir=rtl` and persists |
| 7. Error states | PASS | Wrong password, 404 page, simulated 500 and network failures show graceful messages |

**Known bug found (reproducible, not fixed, outside this batch's scope):** the session is lost when `/auth/me` fails for any reason other than 401. `refresh()` in `src/lib/auth.tsx` has a catch-all that clears the token, so a 5xx, 429, network error or request aborted by navigation signs the user out. Two tests mark it as expected-fail (`test.fail()`), so the suite is green today and will turn red the moment the bug is fixed. Setting `E2E_KNOWN_BUGS=strict` makes them fail now.

**Not tested in a browser:**
- the Books **language UI** (upload picker, badge, edit dialog), which is covered by the API probes and backend tests only;
- Hebrew, and mentor and admin screens;
- Reverb and websockets;
- Google OAuth and the AI/lecture pipeline (no external calls were allowed);
- real email delivery (log mailer only);
- Firefox and Safari.

---

## 5. Feature status updates

Only rows with new evidence are listed. The historical matrix is not edited.

| Row | Feature | Audit status | Status now | Basis |
|---|---|---|---|---|
| 3 | Forgot / reset password | NONFUNCTIONAL | **FUNCTIONAL end to end locally** (UI plus API); real mail delivery UNVERIFIED | Browser flow 2, PasswordResetTest |
| 14 | New course or folder appears in the Summaries filter | PARTIAL | **VERIFIED in browser (local)** | Browser flow 4 |
| 19 | Book upload and signed download | PARTIAL | PARTIAL; upload and ownership verified, signed download not re-tested | Browser flow 3, live probes |
| 21 | "Other" language free text on books | MISSING | **IMPLEMENTED** (API and backend tests verified); UI not browser-tested | BookLanguageTest, live probes 2, 3 and 6 |
| 22 | New book appears immediately | PARTIAL | **VERIFIED in browser (local)**: the card appears after upload | Browser flow 3 |
| 52/53 | Multi-language EN/AR/HE | PARTIAL | PARTIAL; the **mobile switcher gap is closed and browser-verified**; leftover hardcoded English (AUD-P2-016) remains | Mobile spec |
| 64 | Payments, checkout, webhooks | EXCLUDED | EXCLUDED; safe by default; the UI shows the unavailable state without crashing | Browser flow 5, PaymentSecurityTest |
| 68 | Queue worker (timeout 1800) | PARTIAL | PARTIAL; stuck-lecture recovery fixed in code; **production worker UNVERIFIED** | LectureFailureRecoveryTest |
| 69 | Automated tests | PARTIAL | PARTIAL; **478 PHP tests passing** and **23 browser tests** (new); still no frontend unit tests | §1 |

Other changes with test evidence but no feature-sheet row: admin authorization enforced at route level (53 routes), JSON 401 for API guests, and owner scoping on lectures, uploads, decks and summary moves.

---

## 6. Unresolved items

**Production and external (UNVERIFIED, cannot be done from the repo):**
1. Everything in `infra-hardening-batch2-2026-11-05.md` §production checklist: worker command and `--timeout`, Supervisor `stopwaitsecs` of at least 1800, pcntl installed, `queue:restart` after deploy, `REVERB_ALLOWED_ORIGINS` value and `reverb:restart`.
2. Run `php artisan migrate` on each real environment for the new `books.language` column.
3. From batch 1, still open: rotate the WebXceed key, set a real `MAIL_MAILER` and `FRONTEND_URL`, choose a payment provider and set `PAYMENTS_WEBHOOK_SECRET`.

**Decisions for you or the client:**
4. Books language list: English, Hebrew, Arabic, French, Spanish plus "Other", with "Not set" allowed. Confirm or extend.
5. The Books upload dialog has no course picker, so only the Record flow attaches a book to a course from the UI.
6. Anyone can start a conversation with any user (`MessageController::store`). Intended for mentor messaging, or restrict it?
7. `dispatchAfterResponse` rescue runs the lecture pipeline inside the web process for up to 30 minutes. Consider setting `LECTURE_RESCUE_QUEUED_AFTER` to 0 or about 900 in production.
8. Carried over: token revocation on password reset, the rich-text allowlist, tables in AI summaries.

**Bugs and gaps found, not fixed:**
9. Session loss on a non-401 `/auth/me` failure (see §4).
10. `SummaryController::move` validates `course_id` but never uses it, and `folder_items.folder_id` is NOT NULL, so a move with only `course_id` probably returns a 500 instead of a clean error. Not tested.
11. CORS origins are hardcoded in `config/cors.php`, so a local frontend on any other port is blocked. The browser suite works around this with a Chromium flag when the frontend is not on 8080 or 3000.
12. `POST /books` returns `course_id` as a string, while `POST /courses` returns the id as a number.
13. Archived lectures are not excluded from the `summary_id` checks in folder items and quizzes (not a cross-user issue).
14. The same-origin Playwright cache path is outside the repo. If the npm cache is cleared, set `E2E_PLAYWRIGHT_DIR`.

---

## 7. Process notes
- **Worktrees:** each had its own real copy of `vendor`, so tests ran each worktree's own code. This fixed the batch 1 problem where junctioned `vendor` made worktrees load main's code. Worktree g reproduced 413 of 413 before any changes.
- **Line endings:** git here is set to `core.autocrlf=true`, so worktrees check files out as CRLF and a full `eslint .` there shows tens of thousands of false prettier errors. The merged files in main were normalized to LF before the final lint. Your `audit/reverification` file was CRLF originally and was restored byte for byte.
- **Agent J** was cut off once by an API rate limit and was resumed; its work was saved.
- **Backups:** `C:\Eazisols\talimi-batch2-backup-2026-11-05\` holds main's state before and after the merge, every agent's patch, the database backup, the screenshots (`e2e-artifacts\`) and the server logs from the integrated browser run.

---

## 8. Files changed in batch 2 (all uncommitted)

Backend, modified: `bootstrap/app.php`, `routes/api.php`, `config/queue.php`, `config/reverb.php`, `.env.example`, `app/Jobs/ProcessLectureJob.php`, `app/Models/Book.php`, `app/Http/Controllers/Api/V1/{BookController,LectureUploadController}.php`, `app/Http/Requests/{StoreBookRequest,StoreLectureRequest,StoreFlashcardDeckRequest,MoveSummaryRequest}.php`, `app/Http/Resources/BookResource.php`, `tests/Feature/BookCourseOwnershipTest.php`.

Backend, new: `app/Http/Middleware/EnsureUserIsAdmin.php`, `app/Http/Requests/UpdateBookRequest.php`, `database/migrations/2026_11_05_000001_add_language_to_books_table.php`, and tests `CrossUserOwnershipTest`, `AuthAndAdminAccessTest`, `BookLanguageTest`, `QueueAndRealtimeConfigTest`, `LectureFailureRecoveryTest`.

Frontend, modified: `src/components/app/AppShell.tsx`, `src/components/brand/LanguageSwitcher.tsx`, `src/routes/books.tsx`, `src/lib/student-api.ts`, `src/lib/i18n/study.ts`.

New directories and docs: `e2e/` (config, 7 specs, support files, fixture PDF, README), `audit/remediation/infra-hardening-batch2-2026-11-05.md`, and this report.
