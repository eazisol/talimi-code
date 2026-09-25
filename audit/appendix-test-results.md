# Appendix — Automated test results

**Suite:** `php artisan test` from `backend/`  
**Date:** 23 September 2026  

| Metric | Value |
|---|---|
| Tests | 375 |
| Passed (initial full run) | 351 |
| Failed | 24 |
| Assertions | 1410 |
| Frontend / E2E tests | None in `src/` or root `package.json` |

The raw count of 24 failures is **not** 24 product defects.

## Classification of the 24 failures

| Bucket | Count | Meaning |
|---|---|---|
| Email HTTP not recorded | 21 | Local `TALIMI_EMAIL_ENABLED=false` is inherited by PHPUnit because `phpunit.xml` does not set the flag. `EmailService` returns without calling HTTP. `Http::fake()` therefore sees no request. |
| Flashcard PUT contract | 1 | Test expects 422 when only `front` is sent. `UpsertFlashcardRequest` uses `sometimes` on PUT so a partial update is allowed. **Test defect.** |
| HTML Purifier allowlist | 1 | Test expects `<div>` / `<span>` removed. Live `summary` Purifier config allows them. **Spec / test mismatch**, not a crashed sanitizer. |
| Lecture pipeline HTML | 1 | Test expects `content_html` null. `ProcessLectureJob` now stores purified HTML. **Test defect.** |

## Why the email cluster is not a product bug

This audit set `TALIMI_EMAIL_ENABLED=false` so the WebXceed CRM would not be called. That is expected local behaviour. The suite is **not hermetic**: PHPUnit reads the developer `.env` for that flag.

A re-run with the flag forced true still left 13 data-provider cases unrecorded. Isolation remains incomplete. None of this proves production email is broken when the flag is on and a valid key is present.

Password reset is a **separate** stack (Laravel `Password` broker). It failed at runtime with HTTP 500 and is tracked as `AUD-P1-001`, not as one of these 21 PHPUnit rows.

## Targeted suites that passed

| Filter | Result |
|---|---|
| `LectureDurationCapTest` | 6 passed (per-lecture length) |
| `DashboardProgressTest` | 4 passed |
| `ProviderEntitlementTest` | 15 passed |
| `ForumModerationTest` | 7 passed |
| `ImpersonationTest` | 21 passed |
| `SupportReportTest` | 3 passed |

## Coverage comment vs the status sheet

The sheet describes automated tests as “a few PHP tests only” (15%). PHP volume is larger than that (36 test files, 375 cases). Frontend and E2E coverage is absent, so overall product coverage remains partial.
