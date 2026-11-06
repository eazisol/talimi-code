# Development verification: parallel batch 3

**Date:** 2026-11-05 to 2026-11-06
**State of the code:** uncommitted in the main worktree, together with batches 1, 2 and 4. Nothing was committed, pushed or deployed. Your real database was not modified by any agent.
**Final numbers for the combined code are in `development-verification-batch4-2026-11-06.md`.** This file records what batch 3 itself did.

## Agents and results
| Agent | Result |
|---|---|
| A: session stability | `src/lib/auth.tsx` now clears the session only on a confirmed 401 from `/auth/me`. For 429, 5xx, network errors and aborted requests the token is kept and `/auth/me` is retried (every 2 s, up to 3 times, then on the next window focus). The two expected-fail browser tests are now normal passing tests, plus tests for 429/network and for a genuine 401. |
| B: summary move | `POST /summaries/{id}/move` with only `course_id` crashed (500, `folder_items.folder_id` NOT NULL). The UI's "Move to course" sends only `course_id`. It now updates the lecture's course (a summary has no course of its own) and returns 200, inside a transaction. Ownership rules unchanged. 13 new tests; 5 failed on the old code. **Client note:** moving a summary to a course moves its whole lecture, so every summary and artifact of that lecture follows. |
| C: CORS | CORS origins are configurable (`CORS_ALLOWED_ORIGINS`, `CORS_ALLOWED_ORIGIN_PATTERNS`). Production defaults keep the named production hosts and the existing patterns but no longer include localhost; non-production allows any `localhost`/`127.0.0.1` port. `*` with credentials is refused. The Chromium `--disable-web-security` workaround is removed from the browser harness. 10 new tests. The wildcard `*.lovable.app` patterns are still allowed in production by default (client decision). |
| D: books language UI | Browser-tested EN/AR/HE: upload, Other free text, badge, edit, persistence, RTL, keyboard. Fixed a card overflow at 390 px and a raw validation message for invalid typed names (client-side check + EN/AR/HE string). 13 browser tests. |
| E: multilingual | About 105 of about 110 hardcoded English strings in student-facing screens translated (checkout, 404/crash pages, aria-labels, levels, plan names from the API, dates, upload hints, API messages with stable codes). The mobile menu sheet now opens from the right in RTL (it opened on the left). New dictionary-parity browser spec (5 tests). Arabic and Hebrew need a native-speaker review. |
| F: browser matrix | 150 new browser tests: languages EN/AR/HE x desktop/phone across login, forgot/reset, dashboard, courses, books, summaries, folders, checkout, pricing, 404; account and guest language persistence; guest gates; student blocked from admin. |

## Integration fixes made by me in batch 3
- Page actions were hidden on phones; fixed (final version in the batch 4 report).
- Tests that hard-coded the English "Primary" navigation label, and four `test.fail()` markers for pages E then translated, were corrected.
- The "language survives reload" test now waits for the account to load and for the save to finish.
- A duplicate "Processing" admin nav entry and the "Fix and resubmit" link were corrected.

## Results at the end of batch 3 (before batch 4)
- Backend: 501 of 501 passed.
- Browser (integrated code, before the fixes above): 163 passed, 7 failed. All 7 were test expectations or markers that the merged work had made obsolete, plus the language-save timing issue; each was fixed and re-run.
- The first integrated run died partway because its `nohup` servers stopped; it was repeated with harness-managed servers.

## Not verified
Real email, live providers, production worker, Reverb, Safari/Firefox.
