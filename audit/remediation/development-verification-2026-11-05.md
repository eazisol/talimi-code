# Development verification: parallel P1 remediation

**Date:** 2026-11-05
**Scope:** AUD-P1-001, P1-002, P1-003, P1-004, P1-006; AUD-P2-001 (test isolation); AUD-P2-002/P2-029, AUD-P3-003, P3-004 (stale tests); AUD-P1-005 and AUD-P2-004 (infrastructure review only).
**State of the code:** every change is **uncommitted** in the main worktree. Nothing was pushed, deployed or rotated.
**Historical audit files:** not modified. This report and `infra-verification-2026-11-05.md` are new.

Evidence labels used below:

- **EXECUTED**: the command was run on this machine and the result is quoted.
- **UNVERIFIED**: not run. The reason is given.

---

## 1. Results at a glance

| Check | Before (today, with pinned phpunit.xml) | After | Label |
|---|---|---|---|
| Backend `php artisan test` | 375 tests · 359 passed · 16 failed · 0 skipped · 1410 assertions | **413 tests · 413 passed · 0 failed · 0 skipped · 1642 assertions** | EXECUTED |
| Targeted suites (PasswordReset, BookCourseOwnership, PaymentSecurity, NotificationEmail, Phase1ApiGaps, SummaryRichText, Impersonation) | n/a | 154 passed / 154 | EXECUTED |
| Frontend `tsc --noEmit` | 0 errors | 0 errors | EXECUTED |
| Frontend `eslint .` | 0 errors, 11 warnings | 0 errors, 11 warnings (unchanged) | EXECUTED |
| Frontend `vite build` | pass | pass | EXECUTED |
| Live local HTTP probe (`php artisan serve`) | forgot-password returned 500 (audit) | see §4 | EXECUTED |
| Browser UI | n/a | not run, because no frontend file changed | UNVERIFIED |
| Real email delivery, real PSP, production worker | n/a | not run (no production access, no real sends allowed) | UNVERIFIED |

The suite was run from `backend/` in the main worktree, with the developer `.env` in place.

---

## 2. Changes by workstream

### Agent A: test reliability (AUD-P2-001)
- `backend/phpunit.xml`: the existing uncommitted pin is kept as is.
  - It sets `TALIMI_EMAIL_ENABLED=true`, the endpoint and the dummy key `test-dummy-webxceed-key`, and sets `QUEUE=false`.
  - It blanks the AI and Google keys.
- `backend/tests/TestCase.php`: `Http::preventStrayRequests()` now runs in `setUp()`. Any test that makes an unfaked HTTP call now fails, so no test can reach a real provider.
- `backend/tests/Feature/NotificationEmailTest.php`:
  - The hardcoded WebXceed key is removed. The test now asserts the dummy key that phpunit.xml pins.
  - It now asserts exactly one POST per notification (`assertSentCount(1)`).
  - A redundant manual `handle()` call that sent every email twice is removed.
- **Root cause of the 13 remaining email failures:** the test's hardcoded key did not match the pinned dummy key. This was a test defect, not a product defect.
  - Proof: the unmodified test passed 13/13 once the old key was put back into the process environment.
- **Env-independence check:** worktree runs with a hostile `.env` (`TALIMI_EMAIL_ENABLED=false`, `QUEUE=true`, `PAYMENTS_FAKE=false`):
  - with the pin: 372 passed / 3 failed, the same as with no `.env`;
  - without the pin: 349 / 26.
  - This confirms the original "~21 environment failures" claim.

### Agent B: password reset (AUD-P1-001)
- **Root cause confirmed:** with the real mailer, the code threw `RouteNotFoundException: Route [password.reset] not defined`. The failing call was `ResetPassword::toMail`, reached from `AuthController::forgotPassword`.
- `backend/app/Providers/AppServiceProvider.php` now calls `ResetPassword::createUrlUsing`.
  - The link is `rtrim(FRONTEND_URL,'/') . '/reset-password?' . http_build_query([token, email], RFC3986)`.
  - No web route is added and nothing is logged.
- `backend/app/Http/Controllers/Api/V1/AuthController.php` (reset method):
  - All Sanctum tokens are revoked after a successful reset. **This is new behaviour: every device is signed out.**
  - An unknown email now returns the same `PASSWORDS.TOKEN` code as a bad token. Before, `PASSWORDS.USER` revealed which emails have accounts.
  - Forgot-password already returned the same 200 body for every outcome.
- New `backend/tests/Feature/PasswordResetTest.php` (12 tests, 66 assertions) covers:
  - the URL format and encoding;
  - a regression test that renders the real mail;
  - account enumeration (unknown email, throttled request);
  - a successful reset, including old login failing and new login working;
  - token revocation;
  - an invalid token, an expired token and a single-use token;
  - validation errors.
- The frontend `src/routes/reset-password.tsx` already reads `token` and `email` and posts the matching body, so no frontend change was needed.

### Agent C: book ownership (AUD-P1-004)
- `backend/app/Http/Requests/StoreBookRequest.php`: `course_id` is now `nullable|integer|Rule::exists('courses','id')->where('user_id', auth id)`.
  - A foreign course and a non-existent course give an identical 422, so nothing leaks about other users' courses.
  - No file is stored when validation fails.
- No book update or move endpoint exists. `store` is the only path that writes `course_id`, and a test checks that PUT/PATCH stay unavailable.
- New `backend/tests/Feature/BookCourseOwnershipTest.php` (7 tests).
  - Against the unfixed code, the two cross-user tests got 201, so they demonstrably detect the bug.

### Agent D: payment and credential security (AUD-P1-002, P1-003, P1-006)
- `backend/config/services.php`:
  - `payments.fake` is now `(bool) env('PAYMENTS_FAKE', false) && APP_ENV !== 'production'`.
  - There is a new `payments.webhook_secret` setting.
  - `talimi_email.api_key` no longer has a default.
- `backend/.env.example`: the key is blanked, `PAYMENTS_FAKE=false`, and `PAYMENTS_WEBHOOK_SECRET=` is documented.
- `backend/app/Services/PaymentService.php`: `fakePaymentsEnabled()` returns false in production at runtime, even if the config says otherwise. `paymentsAvailable()` is new.
- `backend/app/Http/Controllers/Api/V1/CheckoutController.php`: returns 503 `PAYMENTS_UNAVAILABLE` when no payment method is available.
  - The checkout page shows the server message in its error box.
- `backend/app/Http/Controllers/Api/V1/WebhookController.php`:
  - With no secret configured, it returns 404 and does nothing.
  - With a secret, it requires `X-Talimi-Signature` = hex HMAC-SHA256 of the raw body, compared with `hash_equals`. Anything else gets 401.
  - It no longer logs the full payload.
- `backend/app/Services/EmailService.php`: if email is enabled but the key is blank, it logs a warning and skips the request.
- New `backend/tests/Feature/PaymentSecurityTest.php` (13 tests). It includes a check that `services.php` and `.env.example` contain no 32-character hex literal.

### Agent E: remaining backend failures (AUD-P2-002/P2-029, P3-003, P3-004)
All three failures were **stale tests**. Each replacement test is stricter than the original.

| Test | Evidence | Change |
|---|---|---|
| Flashcard PUT 422 | Request comment says partial updates are intended. Frontend type is `{front?, back?}`. | PUT now requires at least one side and rejects blank sides (`required_without`). Before, it accepted `{}`. The test was rewritten, and tests were added for partial-update preservation and for POST requiring both sides. |
| Purifier `<div>`/`<span>` | The `contentEditable` editor emits a `<div>` per line and uses `dir` plus `text-align`/`direction` for RTL. Stripping `div` merges lines; this was verified on the purifier. | Config kept. The tests now prove that colour, URL styles, event handlers, unknown attributes, invalid `dir` values, img/iframe/object/table are stripped. SPEC.md documents the real allowlist. |
| Pipeline `content_html` null | The editor and PDF export prefer `content_html`. It is purified on set. | The test now asserts that `content_html` equals the purified Markdown HTML. Script, onerror and `javascript:` in the AI output are proven stripped. The AI is still mocked. |

Files: `UpsertFlashcardRequest.php`, `Phase1ApiGapsTest.php` (flashcard tests only), `SummaryRichTextTest.php`, `config/purify.php` (comment only), `SPEC.md`.

### Agent F: infrastructure (read-only)
Full report: `audit/remediation/infra-verification-2026-11-05.md`. It has 32 items, 8 proposed diffs (none applied) and 11 production checks.

Key points:
- **Queue `retry_after`:**
  - On the database connection, which is the default and documented one, it is 2000, above the 1800 s job timeout, so this is fine.
  - Redis and Beanstalkd use 90, which is unsafe if anyone switches to them.
  - SQS has no `retry_after` and depends on its visibility timeout.
- **Correction to AUD-P1-005:** the job's `$timeout = 1800` overrides the worker's `--timeout`. The audit's "30 s worker kills the job" scenario therefore does not happen as described.
  - **The real risks are:**
    - after a timeout, the retry skips a lecture already marked `Transcribing`, so it stays stuck until someone retries it by hand (`$failOnTimeout` is not set);
    - Gemini's worst-case runtime can go over 1800 s;
    - the rescue path runs the pipeline inside PHP-FPM through `dispatchAfterResponse`.
- **Workers:** the repo has no production worker definition. The Forge daemon command is **UNVERIFIED**.
- **Reverb:** `allowed_origins` is hardcoded to `*`. Every channel is private and needs bearer auth, so the risk is low. A missing `REVERB_HOST` in production fails silently. The backend `.env.example` uses port 8080 while the root `.env.example` uses 8081.
- **AUD-P2-027 is already fixed at HEAD:** the frontend has no production API fallback.
- **CORS** gives credentialed access to any `*.lovable.app` and `*.lovableproject.com` origin.
- **Synchronous AI endpoints** can exceed typical gateway timeouts.

---

## 3. P1 status

| ID | Finding | Status after this work | Evidence |
|---|---|---|---|
| AUD-P1-001 | Forgot-password 500 | **Fixed (API level)** | PasswordResetTest 12/12; live probe 200 |
| AUD-P1-002 | Committed WebXceed key default | **Removed from active files** (rotation is external) | `git grep` finds the literal only in historical `audit/` docs; PaymentSecurityTest checks for 32-hex literals |
| AUD-P1-003 | Unsigned payment webhook | **Fixed**: disabled by default, HMAC required when enabled | PaymentSecurityTest; live probe 404 |
| AUD-P1-004 | Book `course_id` not owner-scoped | **Fixed** | BookCourseOwnershipTest 7/7 |
| AUD-P1-005 | Worker timeout | **Reclassified, not fixed**: production is UNVERIFIED; see the Agent F risks | infra report |
| AUD-P1-006 | `PAYMENTS_FAKE` default true | **Fixed**: default false, refused in production | PaymentSecurityTest |

---

## 4. Security and regression evidence (EXECUTED)

Live probe against `php artisan serve` on port 8765, using the developer `.env` (the server was stopped afterwards). No state was written: the email address is unknown and the webhook was rejected.

```
POST /api/v1/auth/forgot-password {"email":"nobody-probe@example.invalid"}
  -> 200 {"message":"Reset link sent"}            (was 500 in the audit)
POST /api/v1/public/webhooks/payments (unsigned)
  -> 404 {"message":"Not Found"}                  (was 200 "received")
POST /api/v1/auth/reset-password (bad token, unknown email)
  -> 400 {"message":"Password reset failed","code":"PASSWORDS.TOKEN"}
```

Negative and regression tests that passed in the combined run:
- **Cross-user:**
  - book attach to another user's course → 422;
  - another user's book → 404.
- **Webhook:**
  - no secret → 404;
  - missing signature → 401;
  - wrong secret or tampered body → 401;
  - valid signature → previous behaviour.
- **Payments:**
  - fake payments off by default → 503 and no subscription;
  - `PAYMENTS_FAKE=true` with `APP_ENV=production` → refused.
- **Password reset:**
  - same response for known and unknown emails;
  - expired and invalid tokens rejected;
  - a token works only once.
- **Sanitizer:** script tags, event handlers, `javascript:` links and disallowed CSS are stripped.
- **Stray HTTP:** any HTTP request a test does not fake now fails the test.

---

## 5. Process notes and incidents

- **Worktree harness issue, found by Agent C and fixed during the run.**
  - Each worktree's `backend/vendor` was a junction to the main repo. Composer therefore resolved `App\`, `Tests\` and `Database\` to the main repo, so a plain `php artisan test` in a worktree tested the main repo's code.
  - The fix was a per-worktree `--bootstrap` that sets `APP_BASE_PATH` and the PSR-4 loaders.
  - All agent counts quoted above come from bootstrapped runs. The authoritative numbers are the combined run in the main worktree (§1).
- **Early unbootstrapped runs.** Agent A ran some tests before the fix, with the provider-key pin removed. Those runs used the main `.env`.
  - That `.env` has **no** Gemini, OpenAI, Google or WebXceed keys set, and has `TALIMI_EMAIL_ENABLED=false`.
  - So no paid AI call or real email was possible from those runs. Unauthenticated outbound requests cannot be fully ruled out.
- **Process environment still overrides phpunit.xml.** A shell or CI variable such as `TALIMI_EMAIL_ENABLED=false` still overrides the pin; adding `force="true"` did not help.
  - Closing this needs a `config([...])` override in `TestCase`. Not done.
  - CI must not export these variables.

---

## 6. Updated feature status (only rows with new evidence)

The historical matrix (`03-feature-verification-matrix.*`) is not edited. The rows below supersede it for development status only.

| Row | Feature | Audit status | New status | Basis |
|---|---|---|---|---|
| 3 | Forgot / reset password | NONFUNCTIONAL | **FUNCTIONAL (API verified)**; mail delivery and UI UNVERIFIED | PasswordResetTest, live probe |
| 8 | AI summary generation | NOT TESTABLE | NOT TESTABLE (live); pipeline test now matches the code and passes | SummaryRichTextTest |
| 9 | Summary page HTML/RTL | PARTIAL | PARTIAL; sanitizer contract documented and tested | SummaryRichTextTest, SPEC.md |
| 19 | Book upload + signed download | PARTIAL | PARTIAL; ownership defect **fixed**; UI not browser-run | BookCourseOwnershipTest |
| 23 | Flashcards CRUD | PARTIAL | PARTIAL; PUT contract fixed and tested (previously failing) | Phase1ApiGapsTest |
| 64 | Payments / checkout / webhooks | EXCLUDED FROM SCOPE | EXCLUDED; now **safe by default** (webhook off, fake mode off, 503) | PaymentSecurityTest |
| 65 | Email notifications | PARTIAL | PARTIAL; suite green with a dummy key; reset link fixed; CRM live UNVERIFIED | NotificationEmailTest, PasswordResetTest |
| 68 | Queue worker (timeout 1800) | PARTIAL | PARTIAL; root cause reclassified (see §2 F); production UNVERIFIED | infra report |
| 69 | Automated tests | PARTIAL | PARTIAL; **413/413 PHP pass**; still no frontend or E2E tests | combined run |

---

## 7. Client decisions and external blockers

**External (cannot be done in the repo):**
1. **Rotate the WebXceed key.** The old value stays in git history, which was not rewritten. Set the new `TALIMI_EMAIL_API_KEY` only in the production environment.
2. **Production mail transport.** Password reset uses Laravel Mail, not the CRM.
   - `MAIL_MAILER` must be a real transport. The `.env.example` default `log` would write reset tokens to the logs.
   - `FRONTEND_URL` must be the production SPA origin.
3. **Payment provider decision.** Checkout returns 503 everywhere until a provider is integrated, or until `PAYMENTS_FAKE=true` is set outside production.
   - Staging environments that used fake checkout must now set it explicitly.
   - `PAYMENTS_WEBHOOK_SECRET` must be provisioned before the webhook can be used.
4. **Production worker.** Confirm the Forge daemon command, Supervisor `stopwaitsecs`, `QUEUE_CONNECTION`, and `config:show queue`. See infra report §4.

**Client or product decisions:**
5. **Token revocation on reset** signs out every device. Keep it (recommended) or drop it; it is one line.
6. **Rich-text allowlist:** keep `div`/`span` (needed by the current editor) or move the editor to `<p>`, which needs a data migration.
7. **Tables in AI summaries** are currently flattened. Should `table` and related tags be allowed?
8. **Inherited from the audit:** free-plan minute policy (AUD-P2-032), real account deletion (AUD-P2-024), WhatsApp and community groups scope.

**Reported, not fixed (same cross-user foreign-key pattern as P1-004):**
- `StoreLectureRequest`: `course_id`, `book_id`.
- `LectureUploadController` inline validation: `course_id`, `book_id`.
- `StoreFlashcardDeckRequest`: `course_id`, `lecture_id`, used by both store and update.
- `MoveSummaryRequest`: `course_id`, `folder_id`.

---

## 8. Changed files (uncommitted)

Modified:
- `backend/.env.example`
- `backend/SPEC.md`
- `backend/phpunit.xml` (pre-existing change, kept)
- `backend/app/Http/Controllers/Api/V1/{AuthController,CheckoutController,WebhookController}.php`
- `backend/app/Http/Requests/{StoreBookRequest,UpsertFlashcardRequest}.php`
- `backend/app/Providers/AppServiceProvider.php`
- `backend/app/Services/{EmailService,PaymentService}.php`
- `backend/config/{purify,services}.php`
- `backend/tests/TestCase.php`
- `backend/tests/Feature/{NotificationEmailTest,Phase1ApiGapsTest,SummaryRichTextTest}.php`

New:
- `backend/tests/Feature/{PasswordResetTest,BookCourseOwnershipTest,PaymentSecurityTest}.php`
- `audit/remediation/development-verification-2026-11-05.md`
- `audit/remediation/infra-verification-2026-11-05.md`

Backup of the per-agent patches and the main worktree's state from before consolidation: `C:\Eazisols\talimi-remediation-backup-2026-11-05\`.
