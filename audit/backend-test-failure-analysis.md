# Backend test-failure analysis

**Project:** Talimi  
**Audit date:** 2026-09-23  
**Mode:** Audit only. Tests and application source were not modified.  
**Suite command:** `php artisan test` from `backend/`  
**Phase 1 totals:** 375 tests, 351 passed, 24 failed, 1410 assertions.

This document classifies every Phase 1 failure. It does not treat a red test as a product defect by default.

---

## 1. How PHPUnit is isolated (and how it is not)

`backend/phpunit.xml` forces:

| Variable | Test value |
|---|---|
| `APP_ENV` | `testing` |
| `DB_CONNECTION` | `sqlite` |
| `DB_DATABASE` | `:memory:` |
| `MAIL_MAILER` | `array` |
| `QUEUE_CONNECTION` | `sync` |
| `CACHE_STORE` / `SESSION_DRIVER` | `array` |

It does **not** set:

- `TALIMI_EMAIL_ENABLED`
- `TALIMI_EMAIL_API_KEY`
- `TALIMI_EMAIL_ENDPOINT`
- `PAYMENTS_FAKE`
- `SUMMARY_MODEL` / AI keys

Laravel therefore inherits those values from the local `backend/.env`. This audit’s `.env` set `TALIMI_EMAIL_ENABLED=false` so the WebXceed CRM would not be called. `EmailService::sendEmail()` returns immediately when that flag is false, so `Http::fake()` records no request.

**This is a PHPUnit isolation defect**, not proof that production email is broken.

`phpunit.xml` also does not force `TALIMI_EMAIL_ENABLED=true`. Re-running `NotificationEmailTest` with `$env:TALIMI_EMAIL_ENABLED="true"` in the process environment still left 13 failures (see §3). That means the leakage is real, and a subset of email tests still fail even when the flag is on.

---

## 2. Classification table

Columns:

- **Product defect?** Application would misbehave for a real user with a correct environment.
- **Test defect?** Assertion or fixture no longer matches the intended contract.
- **Environment issue?** Local `.env` / missing `phpunit.xml` override.

| Test | Failure | Root cause | Product? | Test? | Env? | Priority |
|---|---|---|---|---|---|---|
| `NotificationEmailTest::test_every_interaction_type_sends_an_email` × 13 data sets (`forum reply`, `forum reaction`, `summary ready`, `recording uploaded`, `recording failed`, `booking requested`, `booking accepted`, `booking declined`, `session completed`, `session cancelled`, `direct message`, `mentor approved`, `mentor rejected`) | `An expected request was not recorded` | `EmailService` no-ops when `services.talimi_email.enabled` is false. PHPUnit inherits `TALIMI_EMAIL_ENABLED=false`. Even with the flag forced true for a re-run, 13 of these still failed (see §3). | Unclear for the 13 remaining after flag-on; likely remaining env/config merge or job short-circuit | Partial (hardcodes CRM URL and a committed API key) | **Yes** | P2 |
| `NotificationEmailTest` remaining email-HTTP cases from the Phase 1 20-count (content, RTL, preference, API-trigger cases that `Http::assertSent`) | Same “expected request was not recorded” pattern when the flag is false | Same `EmailService` early return | No (when flag is intentionally false) | No | **Yes** | P2 |
| `AdminUsageResetTest::test_the_user_is_told_when_their_allowance_is_freed` | `Http::assertSent` fails | Reset creates an in-app notification and then emails via `EmailService`. With the flag false, no HTTP call is made. Notification row is still created. | No | No | **Yes** | P2 |
| `Phase1ApiGapsTest::test_update_flashcard_validates_required_content` | Expected **422**, received **200** | Test PUTs `{front: "Only front"}` and expects `back` required. `UpsertFlashcardRequest` uses `sometimes` on PUT so a one-sided update is allowed. Implementation comment: “Updates may send only one side of the card.” | No | **Yes** (stale contract) | No | P3 |
| `SummaryRichTextTest::test_it_strips_inline_styles_and_disallowed_elements` | Stored HTML is `<p>Red</p><div><span>Nested</span></div>`; test forbids `<div` and `<span` | `config/purify.php` `summary` allowlist includes `div[style\|dir]` and `span[style\|dir]`. Inline `style="color:red"` is stripped (layout-only CSS). `iframe`/`img` are stripped. Test / `backend/SPEC.md` still describe a tighter allowlist. | Spec drift; current allowlist is wider than the written spec | **Yes** (and/or spec stale) | No | P2 |
| `SummaryRichTextTest::test_the_ai_pipeline_populates_markdown_and_leaves_html_null` | `content_html` is `'<h1>Generated notes</h1>'`, not null | `ProcessLectureJob` writes `MarkdownService::toHtml($markdownContent)` into `content_html`. Test still expects the older “markdown only” pipeline. | No (product now materializes HTML) | **Yes** | No | P3 |

Phase 1 counted **~21 email-related** + **3 contract** failures = **24**. That split is confirmed:

- Email / environment: **21** (`NotificationEmailTest` cluster + `AdminUsageResetTest::test_the_user_is_told_when_their_allowance_is_freed`)
- Implementation / test-contract: **3** (flashcard PUT, Purifier `<div>`, `ProcessLectureJob` HTML)

---

## 3. Email failures in detail

### 3.1 What the product does

`NotificationService::create()` persists an `AppNotification` and dispatches `SendNotificationEmailJob`. That job calls `EmailService::sendToUser()` → HTTP POST to `config('services.talimi_email.endpoint')` (default `https://crm.webxceed.com/api/send-email`).

`EmailService::sendEmail()`:

```
if (! config('services.talimi_email.enabled')) {
    Log::info('Email suppressed...');
    return;
}
```

Laravel mail (`MAIL_MAILER`) is **not** used for these notifications. Password-reset mail **is** Laravel’s `Password` broker / `ResetPassword` notification (separate stack). That split is why forgot-password can 500 even when CRM email is disabled.

### 3.2 Is this expected local behavior?

For this audit’s `.env`, **yes**: `TALIMI_EMAIL_ENABLED=false` is the intended local kill switch. The 21 failures under that flag are **expected local environment behavior** plus a **PHPUnit isolation defect**.

They are **not** evidence that WebXceed sending is broken in production.

### 3.3 Re-run with `TALIMI_EMAIL_ENABLED=true`

PowerShell: `$env:TALIMI_EMAIL_ENABLED = "true"; php artisan test --filter=NotificationEmailTest`

Result: **31 tests, 18 passed, 13 failed**. All 13 remaining failures are `test_every_interaction_type_sends_an_email` data sets: “An expected request was not recorded.”

Interpretation:

- Several email tests (inline dispatch, after-response, queue flag, failing-email-does-not-break, preference-off) **do** pass once the flag is true. Those were pure environment leakage in Phase 1.
- The 13 data-provider cases still see no HTTP request. Possible causes, not distinguished without changing code:
  1. Process-level env did not override an already-cached `config('services.talimi_email.enabled')` from `.env` in this PHPUnit process.
  2. `SendNotificationEmailJob` skips some types via `wantsEmail()`.
  3. The assertion hardcodes `api_key === 'a7f3b9d2c1e84f6ab0c9d3e8f2b6a1c4'` and the exact CRM URL; a payload mismatch would also fail `assertSent`, but the message was “expected request was not recorded,” i.e. **zero** matching HTTP calls.

**Product defect?** Not proven.  
**Test defect?** The test embeds a live-looking API key (see security review).  
**Environment issue?** Yes — suite is not hermetic.

### 3.4 Verdict on the email cluster

| Question | Answer |
|---|---|
| Expected local behavior with `TALIMI_EMAIL_ENABLED=false`? | Yes for the early-return path |
| PHPUnit isolation defect? | Yes — `phpunit.xml` must set the flag |
| Configuration leakage? | Yes — tests inherit `.env` |
| Actual application defect? | Not established by these 21 failures |

---

## 4. Flashcard PUT (expected 422, got 200)

**Test:** `Tests\Feature\Phase1ApiGapsTest::test_update_flashcard_validates_required_content`  
**Request:** `PUT /api/v1/cards/{id}` with `{ "front": "Only front" }`  
**Expected:** 422, validation error on `back`  
**Actual:** 200

**Implementation:** `UpsertFlashcardRequest`:

```
$required = $this->isMethod('post') ? 'required' : 'sometimes';
'front' => [$required, 'string', 'max:2000'],
'back' => [$required, 'string', 'max:2000'],
```

POST still requires both sides. PUT allows a partial update.

**Verdict:** **Test defect / stale contract.** The implementation is internally consistent. A product defect would exist only if the written API contract still promised both fields on PUT. No such current request-class comment supports that. Priority **P3**.

The user prompt inverted the statuses (“expected 200 but returns 422”). The live failure is the opposite: **expected 422, received 200**.

---

## 5. HTML Purifier (`<div>` remains)

**Test:** `SummaryRichTextTest::test_it_strips_inline_styles_and_disallowed_elements`  
**Input HTML:** `<p style="color:red">Red</p><img .../><iframe .../><div><span>Nested</span></div>`  
**Stored:** `<p>Red</p><div><span>Nested</span></div>`  
**Assertions that hold:** `style=` gone, `<img` gone, `<iframe` gone, text “Red” and “Nested” kept.  
**Assertions that fail:** must not contain `<div` or `<span`.

**Config:** `config/purify.php` set `summary`:

`HTML.Allowed` includes `div[style|dir],span[style|dir]`.  
`CSS.AllowedProperties` is `text-align,direction` only.

`backend/SPEC.md` still describes a narrower allowlist (p, br, h1–h4, strong, … — no `div`).

**Verdict:** **Spec / test drift**, not a sanitizer crash. The live allowlist is **wider** than the test. That is a content-safety review item (see `05` / `06`), not a broken Purifier install. Priority **P2** (XSS surface if editor HTML is trusted too far).

---

## 6. `ProcessLectureJob` writes `content_html`

**Test:** `SummaryRichTextTest::test_the_ai_pipeline_populates_markdown_and_leaves_html_null`  
**Job:** `ProcessLectureJob` line 80: `'content_html' => MarkdownService::toHtml($markdownContent)`  
**Model:** `Summary` casts `content_html` through `PurifyHtmlOnSet:summary`.

**Verdict:** **Test defect.** The pipeline now stores purified HTML so the editor does not have to convert markdown on first open. The test documents an older contract. Priority **P3**.

This is **not** a runtime failure of lecture processing. Live Gemini/OpenAI was not invoked.

---

## 7. Targeted suites that passed in Phase 2

These were re-run and passed. They are not part of the 24.

| Filter | Result | Relevance |
|---|---|---|
| `LectureDurationCapTest` | 6 passed | Free-plan 120-minute cap is enforced server-side |
| `DashboardProgressTest` | 4 passed | Weekly goal, streak, recent summaries/courses use persisted data |
| `ProviderEntitlementTest` | 15 passed | Provider plan gating is real, not a stub |
| `ForumModerationTest` | 7 passed | Forum report + admin moderation path exists |
| `ImpersonationTest` | 21 passed | Impersonation controls are tested |
| `SupportReportTest` | 3 passed | `/support/reports` exists |

---

## 8. Coverage reality vs spreadsheet

Spreadsheet row “Automated tests (PHP/frontend/E2E)” claims **Partial 15%** / “A few PHP tests only.”

Observed:

- **36** PHP test files under `backend/tests/` (33 Feature + 3 Unit)
- **375** tests in the Phase 1 full run
- **No** frontend `*.test.ts` / `*.spec.ts` under `src/`
- Root `package.json` has no `test` script
- No Playwright / Cypress / E2E suite

The PHP suite is larger than “a few tests.” Frontend and E2E coverage is **MISSING**. The 15% claim is directionally right for *product* coverage, wrong as a description of PHP volume.

---

## 9. Do not treat these 24 failures as 24 product bugs

| Bucket | Count | Product impact |
|---|---|---|
| Email HTTP not recorded because CRM is disabled / suite not isolated | 21 | Local/CI hermeticity. Production email still **NOT TESTABLE** here |
| Stale flashcard PUT contract | 1 | None if partial updates are intended |
| Purifier allowlist vs test | 1 | Spec drift; review XSS allowlist |
| Pipeline now writes HTML | 1 | None; editor benefits |

**Remediation is out of scope for this phase.**
