# Execution status — 17 Dec 2026 (pass 2)

Statuses use the pack vocabulary. Nothing below is staging- or live-verified; no browser/visual QA at 390/768/1440 px in EN/HE/AR has been run yet.

## Counts (of 106 source IDs)
- LOCAL_QA_PASS (automated backend evidence): 14 (STUDENT-L-8, C-1, C-2; PROVIDER C-3, ST-3, ST-2, D-5, X-1, X-2, X-3, R-1, SE-2, SE-3 (+ STUDENT-C-1 counted once))
- IMPLEMENTED_LOCAL (tsc/eslint only, no browser QA): ~26
- OPEN / BLOCKED: the rest (see below). Every ID is still in the master tracker.

## Not started / needs more work (honest list)
- STUDENT: AI-1..6, L-9 (AI quality pipeline: needs budget reconciliation before any paid call), ST-1..7, F-1..5, P-1, C-3..5, SP-1..3, M-2..5 (usernames, student messaging, sharing; Q3/Q4 decisions), I-1 (Google live), D-1 (catalogue import: source data missing), L-3..L-7 (RTL parts reported earlier, unverified in browser).
- PROVIDER: A-2 (secure account switching: design needed), S-4/S-5/M-3/M-4 (paid chat thread lifecycle, rating pop-up, booking after offer), ST-1 (move My Students into Community), SE-4..SE-7 (multi-certificate, per-field approval), P-3 (photos), N-3 (push delivery), C-2 (Arabic count plural), C-4 (admin Reports page exists at /admin/forum/reports; verify content), G-4/G-5/G-8 sweeps, MB-1 on dashboard cards, M-1 labels, D-3 wording check.

## Migrations (allowlist, six now)
1. 2026_12_14_100000_provider_plan_audience_backfill
2. 2026_12_17_100000_add_show_email_to_users
3. 2026_12_17_110000_add_admin_reviewed_to_session_reviews (additive nullable column; empty down())
4. 2026_12_17_120000_add_username_to_users (additive nullable columns + unique index on username_lower; empty down())
5. 2026_12_17_130000_create_peer_messaging_tables (peer_conversations, peer_messages, user_blocks, peer_reports, material_shares, users.accept_message_requests; idempotent, empty down())
6. 2026_12_17_140000_create_summary_pipeline_runs (resumable pipeline state; idempotent, empty down())

## Dependency change
- composer: `mpdf/mpdf ^8.3` added (composer.json + composer.lock). The server must run `composer install --no-dev`; storage/app/mpdf must be writable. dompdf stays installed but is no longer used by PdfService. `composer audit` reports advisories (16 packages) — not triaged here.

## mPDF evaluation (RTL_PDF)
Local trial in a scratch dir, then through the real PdfService/Blade template: Arabic letters join correctly, Hebrew and Arabic lines run right-to-left, English inside RTL text keeps order, tables and lists mirror, the em dash renders (autoLangToFont must stay off: a Hebrew fallback font lacked it). Output reviewed as page images (AR, HE) and covered by PdfRtlExportTest. Not tested: very long documents, math beyond simple Unicode, performance under load, images inside RTL documents.


## Pass 3 (2026-12-17)
IMPLEMENTED_LOCAL: STUDENT-L-4, L-6, AI-1 (desktop), AI-2, AI-3, M-2 (backend+settings UI), M-3 (backend). Checks: UsernameTest 6/6, B11 + PlatformSettings 30/30 in one run, tsc clean, eslint 0 errors. No browser QA: no dev server was running and none was started.

## Pass 4 browser QA (2026-12-17)
Local servers: Laravel on 8300 with a disposable SQLite copy migrated to head (4 pending migrations applied cleanly on it), Vite on 8380. The Chrome MCP tool cannot change the viewport, so viewport QA used Playwright (`e2e/specs/feedback-pass3.spec.ts`, 10/10 passed).
- M-2 username: BROWSER-VERIFIED on the settings page at 390/768/1440 in EN/HE/AR: html dir correct, reserved-name message, available message, save, persistence after reload, no horizontal overflow. Screenshots: e2e/artifacts/p3-settings-*.png (gitignored).
- Still NOT browser-verified: L-4 and L-6 (the disposable DB has no providers or recordings; need seeded provider fixtures), AI-1/AI-2/AI-3 on a real summary (needs a summary fixture), forced username prompt at login.
- Observed: at 390px Arabic the providers page header title is truncated ("اعثر على مقدّم الخدمة المناس..."); not fixed yet.

## Checkpoint (end of pass 5, 2026-12-17)
Done and browser-verified (Playwright, disposable SQLite QA DB, servers 8300/8380): M-2 settings + login prompt, L-4 (providers page), AI-1 desktop + phone pinned bar, Arabic providers heading wraps (AppShell h1 line-clamp-2). `e2e/specs/feedback-pass4.spec.ts` 19/19 after fixes; `feedback-pass3.spec.ts` 10/10.
QA fixtures live only in the scratch DB (qa-student, qa-student2, qa-provider, qa-provider2, one 40-section summary, one course). Not in Git.
Next requirement (not started): M-4 message requests/anonymous chat (new tables + controller + UI), then M-5 sharing, AI pipeline, AI-4..6, ST/F/L-9, provider A-2/S-4/S-5/M-3/M-4/SE-4..7/P-3/N-3, SP-1..3, D-1.
Still unverified: L-6 on /record, AI-2 with real markdown answers, MySQL 8.4 migration run, composer audit triage, mPDF long-document/image/math checks.

## Checkpoint (end of pass 6, 2026-12-17)
Batch 1 status: M-2 done except @username on posts; M-3, M-4, M-5 IMPLEMENTED_LOCAL (see tracker rows for exact gaps). Tests: PeerMessagingTest 6/6, MaterialShareTest 3/3, UsernameTest 6/6, B11 + ProviderFeedbackPrivacy (38 in one run); Playwright feedback-pass5 10/10 (full request flow 3/3 stable runs, 9 layout combos EN/HE/AR at 390/768/1440; screenshots p5-peer-390-ar/he inspected).
Bugs found by browser QA and fixed: apiRequest unwraps {data} (my new components crashed); stale-response race when switching Inbox/Requests/Sent.
Env note: `php artisan serve` is single-threaded and Reverb is not running, so notification broadcasts add ~2s per request in the QA environment.
NOT STARTED (next in order): provider A-2 account switching (needs an identity design; email uniqueness must not be weakened), Batch 2 AI pipeline + AI-4..6, Batch 3..7.

## Checkpoint (end of pass 7, 2026-12-17)
Done: AI pipeline implemented locally (see AI-SUMMARY-QUALITY.md section 5 for exact scope and gaps), clickable timestamps browser-verified. SummaryPipelineTest 13/13; Playwright feedback-pass7 2/2.
NOT started in this pass: AI-4/5/6 (Ask Talimi persisted edits, selected-text, source modes), ST-1..7, F-1..5, L-9, anonymous posts/comments, @username on posts, admin report moderation, sharing of quizzes/flashcards/glossary, A-2, all provider batches (paid chat, certificates, photos, push, discovery), MySQL 8.4 migration run, composer audit, mPDF advanced tests.
Next: AI-4/5/6 against the existing AskAiPanel (backend answer/rewrite endpoints already exist), then ST/F/L-9.

## Checkpoint, pass 8 (2026-12-18)
DONE locally (mocked provider, disposable QA DB, nothing deployed): timestamped transcription parsing/merge (setting off by default); pipeline review + one targeted repair; diagram block rendering as purifier-safe tables (RTL arrows, PDF); grounded study materials appendix (glossary, MCQ, open questions with model answers, revision list); benchmark harness (refuses without --budget-reconciled); Ask Talimi AI-4 (persisted title edit, undo, conflict, honest refusal), AI-5 (selection actions, save-then-confirm, revert on failure), AI-6 (material/general source, labels, remembered); L-9 backend (quiz language).
Tests: SummaryPipelineTest 17, TimestampedTranscriptTest 5, DiagramRenderingTest 5 (+Markdown/RichText/PdfRtl 64 total), AiBenchmarkTest 2, AskTalimiEditsTest + ask/authorization/error suites 32, QuizLanguageTest + AI suites 60, feedback-pass8.spec 3/3 (AI route mocked, save real).
NOT done (next, in order): L-9 frontend switch/translate, ST-1..7 (background generation + notification, interactive practice in summary, answer review, flashcards+review merge, open questions with stored answers, quiz rename endpoint + UI, glossary explanation), F-1..5, P-1; Phase 4 (usernames in posts/comments, anonymous posts/comments C-4, report moderation, sharing of other material types, A-2 account switching design); Phase 5 provider items; Phase 6 (mPDF advanced, Composer triage, MySQL 8.4.13 migrations, tracker/xlsx sync, 106-ID reconciliation).
Gates: all remain NO (no real provider, browser sweep at 390/768/1440 and deployment evidence missing).

## Checkpoint, fast staging release (2026-12-18)
Development paused for release. Counts out of 106: FULL 46 (student 15, provider 31), PARTIAL 18 (7/11), NOT STARTED 40 (19/21), BLOCKED external 1, BLOCKED decision 1; live verified 0. Detail: FEEDBACK-106-STATUS-2026-12-18.csv.
Evidence: backend targeted 758 tests (750 passed, 8 skipped, 0 failed); MySQL 8.4.13 six migrations OK (upgrade, fresh, idempotent); tsc exit 0; production build exit 0; composer audit 81 advisories untriaged/not upgraded; full Playwright and full backend suite deliberately not run.
Release document: docs/release/STAGING-RELEASE-FEEDBACK-2026-12-18.md. Verdict: GO staging, NO-GO production. AI pipeline stays OFF. Resume after deployment with Phase 3 (L-9 UI, ST-1..7, F-1..4, P-1).
