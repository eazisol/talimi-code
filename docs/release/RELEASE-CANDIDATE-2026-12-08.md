# Release candidate 2026-12-08 (local, uncommitted) - chunked transcription, AI cost accuracy, field status QA

Nothing here is committed, pushed or deployed. Owner approval is required for each step below.

## What is in the candidate (on top of the Zoom work already in the working tree)

| Area | Change |
| --- | --- |
| Long recordings | Persistent chunked transcription: default 15 min, maximum 30 min, adaptive split when the model returns the token-limit 400, resume without re-sending or re-billing finished chunks, ordered merge, progress 20-54 % |
| Usage capture | Transcription usage read from `usage.total_*_tokens` or `usageMetadata`; thinking tokens stored (`ai_requests.thought_tokens`) |
| Cost accuracy | Thinking tokens billed at the output rate; token rates take precedence and the per-minute rate is only a fallback (no double counting); unknown stays Unknown |
| Admin Expenses | `thought_tokens` in summary totals and CSV; every filter and effective-dated rate selection covered by tests |
| Field status QA | New browser matrix spec: all providers x EN/AR/HE x desktop/tablet/phone |
| Docs | `docs/deployment/FFMPEG_SETUP.md`, cost report and corrections in `audit/remediation/gemini-live-2026-12-08/` |

## Exact changed files

Modified: `.gitignore`, `AGENTS.md`, `backend/.env.example`, `backend/app/Http/Controllers/Api/V1/AdminExpensesController.php`,
`backend/app/Integrations/Services/IntegrationManager.php`, `backend/app/Models/AiRequest.php`, `backend/app/Jobs/ProcessLectureJob.php`, `backend/app/Services/LectureRetry.php`, `backend/app/Services/AiUsageRecorder.php`,
`backend/app/Services/GeminiService.php`, `backend/tests/Feature/AdminExpensesTest.php`, `docs/PROJECT_MEMORY.md`,
`docs/TALIMI_PROJECT_PROGRESS.md`, `docs/Talimi_Project_Status.xlsx`, `docs/integrations/CONFIGURATION_GUIDE_STATUS.md`,
`e2e/live/s12-closeouts.mjs`, `frontend/src/components/admin/integrations/{IntegrationPanel,SchemaForm}.tsx`,
`frontend/src/lib/i18n/integrations.ts`, `frontend/src/lib/integrations-api.ts`.

New: `backend/app/Exceptions/AiInputTooLargeException.php`, `backend/app/Models/LectureTranscriptChunk.php`,
`backend/app/Services/AudioChunker.php`, `backend/app/Services/TranscriptMerger.php`, `backend/app/Exceptions/TranscriptionBudgetReachedException.php`, `backend/app/Services/Concerns/ChunkedTranscription.php`, `backend/config/media.php`,
`backend/database/migrations/2026_12_08_100000_create_lecture_transcript_chunks.php`, `backend/tests/Feature/ChunkedTranscriptionTest.php`, `backend/tests/Feature/RealFfmpegMediaTest.php`, `backend/tests/Feature/LongTranscriptionQueueTest.php`, `backend/tests/Unit/TranscriptMergerTest.php`, `docs/deployment/MYSQL_MIGRATION_REHEARSAL.md`, `audit/remediation/final-reconciliation-2026-12-08/*`,
`backend/tests/Feature/Integrations/IntegrationFieldStatusTest.php`, `docs/deployment/FFMPEG_SETUP.md`, `docs/release/RELEASE-CANDIDATE-2026-12-08.md`,
`e2e/specs/integration-field-status.spec.ts`, `e2e/specs/integration-field-status-matrix.spec.ts`, `frontend/src/components/admin/integrations/FieldStatus.tsx`,
`e2e/live/g1..g10 *.mjs`, `audit/remediation/gemini-live-2026-12-08/*`.
The Zoom implementation files from the earlier approved task are also still uncommitted in the working tree (see `git status`).

## Migration requirements

One additive migration: `2026_12_08_100000_create_lecture_transcript_chunks` creates `lecture_transcript_chunks` and adds nullable
`ai_requests.thought_tokens`. No data is changed or deleted; historical AI cost rows stay as recorded (never re-priced). Runs on SQLite
(verified on a scratch copy); the MySQL run was not performed here: follow `docs/deployment/MYSQL_MIGRATION_REHEARSAL.md` on a disposable staging copy first.

## Deployment steps (owner)

1. Approve commit and deployment (no agent commits, pushes or deploys).
2. Install FFmpeg/FFprobe portably and set `FFMPEG_BINARY` / `FFPROBE_BINARY` in `backend/.env` (`docs/deployment/FFMPEG_SETUP.md`).
3. `php artisan migrate --force`, `php artisan config:cache`, `php artisan queue:restart`.
4. From 2027-01-01 check in Admin > Expenses that an effective-dated rate row exists for gemini-3.6-flash (input 1.50, output 7.50 USD per 1M; before that 0.75 / 3.75).
5. Owner-approved live test inside the remaining USD 5 budget: 90 and 120 minute MP3/M4A with dedicated QA accounts, plus a real video file with audio and video tracks; then confirm the real Interactions usage field names and compare with the Google invoice.

## Phase 1 additions (2026-12-09)

- #51: social preview image now the site's own brand file (`frontend/src/routes/__root.tsx`, optional env `VITE_SITE_URL`, documented in `frontend/.env.example`); new guard spec `e2e/specs/brand-social-image.spec.ts`.
- RTL: logical start/end utilities in `AskAiPanel.tsx` (bubble tails, margins, docked panel mirrors in Arabic/Hebrew) and the split button in `summaries.$id.tsx`.
- Trackers: `audit/remediation/phase1-2026-12-09/` (six status dimensions A-F), open client questions in `CLIENT-DECISIONS-OPEN.md`. Core development 119/120; the one open row is M2-07 (client decision).
- New env (optional): `VITE_SITE_URL` (frontend build). Changed files: `frontend/src/routes/__root.tsx`, `frontend/src/components/app/AskAiPanel.tsx`, `frontend/src/routes/summaries.$id.tsx`, `frontend/.env.example`, `e2e/specs/brand-social-image.spec.ts`, `AGENTS.md`, the phase1 audit folder.

## Safety rules of the chunk pipeline (all covered by tests)

- Each chunk after the first re-reads 6 s of audio before its start; the repeated text is removed by `TranscriptMerger` (word-level, no match = keep both, never drop speech).
- A chunk whose audio FFmpeg `silencedetect` proves silent is finished without any provider call (no request, no cost); a silent chunk never fails the lecture. Failure to analyse is never treated as silence.
- The plan uses the shorter of the FFprobe length and the real decoded length (truncated/damaged uploads), else the declared length.
- Ambiguous provider outcomes (timeout, killed worker after upload): at most 2 submissions per chunk (one re-send), then the chunk fails with `ambiguous_provider_state`; a token-limit 400 splits the chunk, never an unchanged retry; rate-limit/quota waits do not burn attempts.
- Completeness gate: the done leaves must tile 0 -> total without gaps before any summary is produced; implausible density (> 450 words/min) rejects a chunk (usage still recorded).
- Job: timeout 1800 s, `retry_after` 2000 s (> timeout), work budget 1300 s then the job re-queues itself (5 s delay) and resumes at the first unfinished chunk; manual Retry resets only failed chunks. Atomic claim + per-lecture lock prevent duplicate processing.

## Test evidence (2026-12-08, this working tree)

| Check | Result |
| --- | --- |
| Backend, full suite (`php artisan test`) | 1501 tests: 1485 passed, 16 skipped (real-FFmpeg tests need `TALIMI_TEST_FFMPEG_DIR`), 0 failed |
| Real FFmpeg, `RealFfmpegMediaTest` (FFmpeg 9.1 portable, Gemini mocked) | 16 / 16 passed: WAV, MP3, M4A, WebM, MP4 and WebM with real video; 30/60/90/120 min; silence; boundary speech; corrupted; truncated; wrong declared length; interrupted/resume |
| Chunk / merger / queue focused | ChunkedTranscriptionTest 17, TranscriptMergerTest 9, LongTranscriptionQueueTest 2, QueueAndRealtimeConfigTest, LectureFailureRecoveryTest, LectureRetryTest: all pass |
| Frontend | `tsc --noEmit` 0 errors; ESLint 0 errors apart from CRLF/Prettier line-ending noise of the checkout; `npm run build` succeeds |
| Playwright (scratch DB with seeded colleges/plans, mocked providers) | Every spec file has a passing run: base 91, legacy 64, googleb5 27 passed, 0 failed; fake phase 23 passed + 11 failed while the machine slept, those 4 spec files re-run alone 31 passed / 0 failed; focused b5-flow-guest 11/11 and b5-mentor-social 6/6; field-status matrix 10/10. No product defect found; fixed test-environment gaps and two stale spec expectations. One uninterrupted single full run was NOT obtained (details: `docs/TALIMI_PROJECT_PROGRESS.md`) |
| MySQL | NOT run (no MySQL locally): `docs/deployment/MYSQL_MIGRATION_REHEARSAL.md` |
| Live Gemini after this change | NOT run (no paid request; owner deploys first) |

All AI answers in tests are mocked; nothing here is live verification. No figure is labelled billed.

## Known limits

- Overlap de-duplication is text based: a real model may word the same audio differently at the seam; with no confident match both texts are kept (a repeated phrase is possible, lost speech is not). Real-model behaviour is unproven until the live test.
- Real-FFmpeg tests run only where `TALIMI_TEST_FFMPEG_DIR` is set (skipped otherwise).
- A 120-minute lecture is 8+ sequential chunks across about two worker runs; the Scheduler stays off (owner approval).

## Suggested commit message

```
feat(ai): chunked transcription for long lectures, accurate AI cost tracking

- Transcribe recordings over 30 min in persistent 15 min chunks (max 30) with FFmpeg, 6 s lead overlap with
  text de-duplication, silent chunks never sent, completeness gate; split a chunk on the model's input-token 400
  instead of retrying it; resume without re-sending or re-billing finished chunks; job re-queues itself after its time budget
- Record transcription usage and thinking tokens (ai_requests.thought_tokens); bill thinking at the output rate;
  price tokens first and use the per-minute rate only as fallback (no double counting); unknown stays unknown
- Admin Expenses: thought_tokens in totals and CSV; tests for every filter and effective-dated rates
- Field status QA matrix (providers x EN/AR/HE x desktop/tablet/phone); portable FFmpeg setup doc
- Docs, trackers and cost report corrected (63-minute sample retracted)

Migration: 2026_12_08_100000_create_lecture_transcript_chunks (additive)

Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
```
