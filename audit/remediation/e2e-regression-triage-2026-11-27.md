# Full Playwright regression — triage (2026-11-27)

Local run against disposable SQLite copies and stubbed providers (`node e2e/run-all.mjs`), never against the real
database, CPA or production. Nothing here is live verification.

## Results

| Run | Scope | PASS | FAIL | SKIP |
|---|---|---|---|---|
| Full run on the tree before the fixes below | 61 + 5 + 1 + 5 spec files, 4 phases | 609 | 77 | 9 |
| Re-run of the 24 affected specs | 4 phases | 318 | 20 | 7 |
| Re-run of 11 specs | 3 phases | 144 | 3 | 1 |
| Re-run of 5 specs (Ask AI, summary filter, recording AI) | 3 phases | 57 | 0 | 0 |

Every one of the 77 first-run failures is classified below and re-run green. The 9 skipped tests are `test.skip`/conditional skips
reported by Playwright; they were not individually reviewed in this pass. The full 695-test run was not repeated end to end after the last fixes
(a complete run takes about 2.5 hours); the affected specs were re-run in full instead. A post-formatting smoke run is
recorded in the progress log.

## Classification (counts recounted from the 77 first-run failures; 7 + 18 + 39 + 10 + 3 = 77)

| Class | N | Failures, evidence and action |
|---|---|---|
| **Application bug (fixed)** | 7 | Admin dashboard moderation queue showed backend English for type/status/age: `b5-admin-mentor-i18n` ar/he (2). Backend now sends raw `target_type`/`created_at`, UI translates; new `admin-moderation-i18n.spec.ts` checks en/ar/he. Summary editor Undo/Redo titles untranslated: `i18n-all-pages` summaries ar/he (2). English provider/field labels missing from the `en` dictionary: `i18n-parity` (1). Ask AI panel dropped the student's question when the history fetch resolved after sending: `ai-summary` EN history (1, found while fixing the dialog-to-panel drift). `/study?deck=<id>` opened the deck on the wrong tab: `b5-flow-student-day` deep link (1). |
| **Application bug + outdated stub (Google link flow, fixed)** | 18 | `calendar-google` (7) and `b5-google-flows` (11). The `/auth/google/complete` page confirmed the one-time code twice under React StrictMode (second call 400 overwrote the success) - app fix. The stubs returned no/incorrect granted scopes while the app now reads scopes from the token response - `google-stub-b5`, `google-stub-f`, `fake-google` updated. Also `drive/status` gained `import_enabled` and the provider calendar card is on `/mentor/sessions`. |
| **Outdated test (updated to the committed / required design)** | 39 | Sidebar has one "Study" entry (CM-B2-06): `lang-matrix` (6), `role-isolation` (1), `summaries-filter` (2). Ask AI is a persistent side panel (CM-B3-01): `ai-summary` (6), `b5-ai-failures-quota` (3), `b5-ai-study` (6). Planner has an Exams tab: `b11-planner-reminders` ar/he (2). Signed-in users are redirected from `/login` (CM-B6-04): `matrix-flows` (3). Integration routes need an explicit grant and "not configured" 503s are the documented answer: `flow-permissions` (4). Flashcards live on the Study "Flashcards" tab: `b5-flow-student-day` journeys (3). Google link ends in confirm-link: `flow-calendar-google` (2). A provider 5xx is a transient outage by design, so the Failed-with-reason test uses a deterministic 400: `flow-recording-ai` (1). |
| **Test-data / harness issue (fixed)** | 10 | 60 requests/minute per-user limit and a hydration race in a long journey: `b11-planner-reminders` desktop (1). A header icon matched `nth(4)` before the review form rendered and signed the student out: `b5-flow-mentor-student` (3). English user-authored posts left in the shared DB by other specs: `i18n-all-pages` community ar/he (2, titles now prefixed `E2E`). Sidebar width read mid-animation and a strict-mode locator: `b6-sidebar-collapse` (2). Hidden duplicate language-switcher: `mobile-rtl` (1). `unroute` with a pending CDN handler: `b5-video-to-mp3` (1). |
| **Environment issue** | 3 | Parallel diagnostic runs deleted the shared Playwright artifacts folder (`ENOENT`): `b5-study-share` (1) and `whatsapp-module` (1) - both pass alone and in re-runs. `mentors-marketplace` load-more count under heavy load (1): passed on every re-run, not reproduced. |
| **External dependency** | 0 | None of the failures needed a real provider. Real Gemini, Google, Green API and SMTP remain unverified. |

## Reproduce

`node e2e/run-all.mjs --db-source <migrated + seeded sqlite>` from the repository root (add `--only a,b` to select
specs, `--api-port/--fe-port/--stub-port` for a second run, never two runs against one artifacts folder).
