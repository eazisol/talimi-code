# Staging release: client feedback batch (passes 1-8), 2026-12-18

Prepared for the owner's MANUAL deployment. Nothing was committed, pushed, deployed or activated; no paid or live provider call was made.
Baseline: HEAD `a8dd7c1` (Stripe test/live environments). Branch: `staging`.

## 1. Verdict

**GO for STAGING (test environment), NO-GO for production and for any live provider activation.**
Reasons for GO: 758 targeted backend tests passed (8 pre-existing skips, 0 failed), TypeScript clean, production build succeeds, the 6 pending migrations apply cleanly on MySQL 8.4.13 (upgrade with data kept, fresh install, idempotent), the new AI pipeline is OFF by default.
Reasons it is not "complete": 40 of 106 feedback items are not started, 18 are partial, nothing is live-verified, the AI pipeline quality is NOT verified, 81 Composer advisories are untriaged (see 6).

## 2. Feedback counts (out of 106; source `docs/qa/client-feedback-2026-12/FEEDBACK-106-STATUS-2026-12-18.csv`)

| Bucket | Total | Student (43) | Provider (63) |
|---|---|---|---|
| Fully implemented (working tree + local tests; deployment ready, staging check pending) | 46 | 15 | 31 |
| Partially implemented (incl. 15 earlier claims not re-verified, AI-5, G-4, L-9) | 18 | 7 | 11 |
| Not started (deferred until after this deployment) | 40 | 19 | 21 |
| Blocked: external dependency (I-1) | 1 | 1 | 0 |
| Blocked: client decision (F-5 glossary vs Move) | 1 | 1 | 0 |
| **Remaining (not fully implemented)** | **60** | 28 | 32 |
| Live verified | 0 | 0 | 0 |

Deployment ready = the 46 fully implemented items plus the 6 migrations; partial items ship in their current safe state.

## 3. What ships and what stays off

- Ships: items listed as fully implemented; usernames, peer message requests, material sharing (summary, view-only), student directory removal, provider/earnings/session fixes, mPDF export for AR/HE/EN, Ask Talimi AI-4/5/6, safe Markdown, saved posts.
- **OFF by default (no UI exposure, no calls):** summary pipeline (`ai.summary_pipeline_mode` = off), transcript timestamps (`ai.transcript_timestamps` = false), `ai_pipeline.review` and `ai_pipeline.study_materials` only act when the pipeline mode is on. The `ai:benchmark` command refuses without `--budget-reconciled`.
- Not built, so nothing to disable: ST-1..7, F-1..5, P-1, anonymous posts, report moderation, provider paid-chat lifecycle, certificates, photos, push.

## 4. Migration allowlist (exactly six, in this order)

1. `2026_12_14_100000_provider_plan_audience_backfill`
2. `2026_12_17_100000_add_show_email_to_users`
3. `2026_12_17_110000_add_admin_reviewed_to_session_reviews`
4. `2026_12_17_120000_add_username_to_users`
5. `2026_12_17_130000_create_peer_messaging_tables`
6. `2026_12_17_140000_create_summary_pipeline_runs`

MySQL 8.4.13 rehearsal (disposable Docker container, removed afterwards): baseline = HEAD migrations (115) with 2 seeded users; 6 pending before, 0 after, users 2 -> 2; `username_lower` unique; all six new tables present; `session_reviews.admin_reviewed_at` present; fresh install = 121 migrations recorded, 0 pending. Targeted suite on MySQL: 53/54 passed; the one failure was a test asserting JSON key order (MySQL reorders JSON keys); the test now compares order-insensitively and passes on SQLite, it was not re-run on MySQL. Rollback of these migrations is the database backup (take it before `migrate`).

## 5. Dependencies and environment

- Composer: `mpdf/mpdf ^8.3` added (replaces dompdf rendering). On the server run `composer install --no-dev --optimize-autoloader`; `storage/app/mpdf` must be writable by the web user (mPDF temp dir). Not needed: new env variables.
- npm: `@radix-ui/react-direction ^1.1.4`; run `npm ci` then `NITRO_PRESET=node-server npm run build` (build verified).
- New config files: `backend/config/ai_pipeline.php`, `backend/config/usernames.php`. New Platform Settings (admin-managed, registered in `SettingsRegistry`): `ai.summary_pipeline_mode` (off), `ai.summary_pipeline_max_calls`, `ai.summary_pipeline_max_tokens`, `ai.transcript_timestamps` (off), `communication.username_change_days`. No change needed in Admin > Integrations.
- After deploy: `php artisan config:cache`, `route:cache`; restart queue workers. Scheduler stays OFF.

## 6. Security advisories (composer audit)

81 advisories in 16 packages, all pre-existing dependencies (none from mpdf): guzzlehttp/guzzle, guzzlehttp/psr7, james-heinrich/getid3, laravel/framework (13.x/12.x whereRelation operator injection), laravel/pint (dev), league/commonmark, masterminds/html5, nesbot/carbon, phpseclib/phpseclib, symfony/{error-handler,http-foundation,http-kernel,mailer,mime,routing}, vlucas/phpdotenv. **Not upgraded in this release** (a `composer update` changes the framework and is a regression risk for a fast release). Recommendation: a dedicated follow-up release `composer update` of laravel/framework and symfony/*, guzzle, then the targeted suites. Owner decision needed on timing.

## 7. Deployment steps (manual)

1. Confirm the commit contains none of: `feedbacks.zip`, `.claude/settings.json`, `scratch/`, any `.env`, recordings or QA credentials (use the explicit `git add` list below, never `git add -A`).
2. Back up the staging database (`mysqldump --single-transaction --routines --triggers`) and check the dump ends with "Dump completed".
3. Deploy code; `composer install --no-dev --optimize-autoloader`; ensure `storage/app/mpdf` is writable.
4. `php artisan migrate --force` (six migrations); confirm `migrate:status` shows none pending.
5. `npm ci && NITRO_PRESET=node-server npm run build`; restart the frontend and the queue workers; clear/cached config and routes.
6. Smoke: login (password eye), summary page (Ask Talimi source switch, title change), PDF export in Hebrew and Arabic, set a username, send a message request, saved posts filter, provider earnings page.
7. Confirm Platform Settings > AI shows the pipeline OFF.

## 8. Rollback plan

Restore the pre-deploy database dump, redeploy the previous release (`a8dd7c1` build), restart workers. The new tables/columns are additive and harmless if code is rolled back alone (older code ignores them), so a code-only rollback is possible when no data restore is needed; do not drop the new tables manually.

## 9. Known limitations to tell the client

AI pipeline, timestamps, diagrams and study-material appendix are verified only with a mocked provider and stay OFF. Ask Talimi edits: only the title can be changed from chat; passages use "Change this" in the selection toolbar (edit mode). Peer sharing is view-only (provisional decision). Usernames are exact-match search only (provisional). Provider-to-student ratings stay restricted.

## 10. Test evidence (this release run)

- Backend targeted (SQLite): `php artisan test --filter=<AI, pipeline, diagrams, ask, quiz, markdown, PDF, settings, authorization matrix, sessions, reviews, usernames, peer messaging, sharing, saved posts, subjects, Stripe, earnings, role isolation, profile, lecture, integration>`: 758 tests, 750 passed, 8 skipped, 0 failed.
- MySQL 8.4.13: migrations as in 4; targeted suite 53/54 then fixed (see 4).
- Frontend: `npx tsc --noEmit -p .` exit 0; `vite build` (node-server preset) exit 0.
- Browser: `e2e/specs/feedback-pass8.spec.ts` 3/3 and earlier pass 3-7 specs on a disposable database (AI mocked). The full Playwright regression was deliberately NOT run.

## 11. Changed files

Excluded on purpose from the commit: `.claude/settings.json` (local tool setting), `feedbacks.zip` (client archive, now in `.gitignore`), `scratch/`.

### Backend (app, config, routes, resources, seeders) (56)

- `backend/app/Http/Controllers/Api/V1/AdminController.php`
- `backend/app/Http/Controllers/Api/V1/AskAiController.php`
- `backend/app/Http/Controllers/Api/V1/ForumController.php`
- `backend/app/Http/Controllers/Api/V1/LectureController.php`
- `backend/app/Http/Controllers/Api/V1/MentorEarningsController.php`
- `backend/app/Http/Controllers/Api/V1/MentorProfileController.php`
- `backend/app/Http/Controllers/Api/V1/QuizController.php`
- `backend/app/Http/Controllers/Api/V1/SessionController.php`
- `backend/app/Http/Controllers/Api/V1/SessionReviewController.php`
- `backend/app/Http/Controllers/Api/V1/StudentDirectoryController.php`
- `backend/app/Http/Controllers/Api/V1/SubjectController.php`
- `backend/app/Http/Requests/StoreQuizRequest.php`
- `backend/app/Http/Requests/UpdateProfileRequest.php`
- `backend/app/Http/Resources/ForumThreadResource.php`
- `backend/app/Http/Resources/MentorSessionResource.php`
- `backend/app/Http/Resources/SessionReviewResource.php`
- `backend/app/Http/Resources/UserResource.php`
- `backend/app/Jobs/ProcessLectureJob.php`
- `backend/app/Models/SessionReview.php`
- `backend/app/Models/User.php`
- `backend/app/Services/AiService.php`
- `backend/app/Services/Concerns/ChunkedTranscription.php`
- `backend/app/Services/Contracts/AiSummaryProvider.php`
- `backend/app/Services/GeminiService.php`
- `backend/app/Services/GoogleService.php`
- `backend/app/Services/MarkdownService.php`
- `backend/app/Services/OpenAiService.php`
- `backend/app/Services/PdfService.php`
- `backend/app/Settings/SettingsRegistry.php`
- `backend/composer.json`
- `backend/composer.lock`
- `backend/config/media.php`
- `backend/database/seeders/ChatbotOptionSeeder.php`
- `backend/database/seeders/PlanSeeder.php`
- `backend/resources/views/pdf/summary.blade.php`
- `backend/routes/api.php`
- `backend/app/Console/Commands/AiBenchmark.php`
- `backend/app/Http/Controllers/Api/V1/MaterialShareController.php`
- `backend/app/Http/Controllers/Api/V1/PeerMessageController.php`
- `backend/app/Http/Controllers/Api/V1/UsernameController.php`
- `backend/app/Models/MaterialShare.php`
- `backend/app/Models/PeerConversation.php`
- `backend/app/Models/PeerMessage.php`
- `backend/app/Models/PeerReport.php`
- `backend/app/Models/SummaryPipelineRun.php`
- `backend/app/Models/UserBlock.php`
- `backend/app/Services/DiagramRenderer.php`
- `backend/app/Services/SummaryPipeline/BenchmarkMetrics.php`
- `backend/app/Services/SummaryPipeline/QualityChecker.php`
- `backend/app/Services/SummaryPipeline/SummaryPipeline.php`
- `backend/app/Services/SummaryPipeline/TranscriptSegmenter.php`
- `backend/app/Services/TimestampedTranscript.php`
- `backend/app/Support/AiLanguage.php`
- `backend/app/Support/EditIntent.php`
- `backend/config/ai_pipeline.php`
- `backend/config/usernames.php`

### Migrations (allowlist, see below) (6)

- `backend/database/migrations/2026_12_14_100000_provider_plan_audience_backfill.php`
- `backend/database/migrations/2026_12_17_100000_add_show_email_to_users.php`
- `backend/database/migrations/2026_12_17_110000_add_admin_reviewed_to_session_reviews.php`
- `backend/database/migrations/2026_12_17_120000_add_username_to_users.php`
- `backend/database/migrations/2026_12_17_130000_create_peer_messaging_tables.php`
- `backend/database/migrations/2026_12_17_140000_create_summary_pipeline_runs.php`

### Backend tests (16)

- `backend/tests/Feature/B11AuthorizationMatrixTest.php`
- `backend/tests/Feature/SessionB4Test.php`
- `backend/tests/Feature/StripePaymentsTest.php`
- `backend/tests/Feature/SubjectCatalogTest.php`
- `backend/tests/Feature/AiBenchmarkTest.php`
- `backend/tests/Feature/AskTalimiEditsTest.php`
- `backend/tests/Feature/DiagramRenderingTest.php`
- `backend/tests/Feature/ForumSavedPostsTest.php`
- `backend/tests/Feature/MaterialShareTest.php`
- `backend/tests/Feature/PdfRtlExportTest.php`
- `backend/tests/Feature/PeerMessagingTest.php`
- `backend/tests/Feature/ProviderFeedbackPrivacyTest.php`
- `backend/tests/Feature/QuizLanguageTest.php`
- `backend/tests/Feature/SummaryPipelineTest.php`
- `backend/tests/Feature/TimestampedTranscriptTest.php`
- `backend/tests/Feature/UsernameTest.php`

### Frontend (82)

- `frontend/package-lock.json`
- `frontend/package.json`
- `frontend/src/components/app/AppShell.tsx`
- `frontend/src/components/app/AskAiPanel.tsx`
- `frontend/src/components/app/AssistantBot.tsx`
- `frontend/src/components/app/GlobalSearch.tsx`
- `frontend/src/components/app/LiveMessages.tsx`
- `frontend/src/components/community/Forum.tsx`
- `frontend/src/components/mentor/AvailabilityEditor.tsx`
- `frontend/src/components/sessions/PendingRatingsCard.tsx`
- `frontend/src/components/ui/dialog.tsx`
- `frontend/src/components/ui/progress.tsx`
- `frontend/src/components/ui/sheet.tsx`
- `frontend/src/components/ui/switch.tsx`
- `frontend/src/lib/admin-api.ts`
- `frontend/src/lib/auth.tsx`
- `frontend/src/lib/forum-api.ts`
- `frontend/src/lib/i18n-app.ts`
- `frontend/src/lib/i18n-lang.ts`
- `frontend/src/lib/i18n.tsx`
- `frontend/src/lib/i18n/account.ts`
- `frontend/src/lib/i18n/admin-content.ts`
- `frontend/src/lib/i18n/admin-people.ts`
- `frontend/src/lib/i18n/app-extra.ts`
- `frontend/src/lib/i18n/assistant-g5.ts`
- `frontend/src/lib/i18n/auth.ts`
- `frontend/src/lib/i18n/document-summary.ts`
- `frontend/src/lib/i18n/integrations.ts`
- `frontend/src/lib/i18n/lecture-errors-b5.ts`
- `frontend/src/lib/i18n/marketing-content.ts`
- `frontend/src/lib/i18n/marketing-core.ts`
- `frontend/src/lib/i18n/mentor-b5.ts`
- `frontend/src/lib/i18n/mentor-pages.ts`
- `frontend/src/lib/i18n/multilingual-b8.ts`
- `frontend/src/lib/i18n/n7.ts`
- `frontend/src/lib/i18n/platform-settings-texts.ts`
- `frontend/src/lib/i18n/platform-settings.ts`
- `frontend/src/lib/i18n/record.ts`
- `frontend/src/lib/i18n/sensitive-prefs.ts`
- `frontend/src/lib/i18n/social.ts`
- `frontend/src/lib/i18n/stripe-payments.ts`
- `frontend/src/lib/i18n/study-b5.ts`
- `frontend/src/lib/i18n/study.ts`
- `frontend/src/lib/i18n/whatsapp-module.ts`
- `frontend/src/lib/i18n/zoom-meetings.ts`
- `frontend/src/lib/mentor-api.ts`
- `frontend/src/lib/notification-text.ts`
- `frontend/src/lib/sessions-api.ts`
- `frontend/src/lib/student-api.ts`
- `frontend/src/lib/timezone.ts`
- `frontend/src/lib/upload-manager.ts`
- `frontend/src/routeTree.gen.ts`
- `frontend/src/routes/__root.tsx`
- `frontend/src/routes/community.tsx`
- `frontend/src/routes/login.tsx`
- `frontend/src/routes/mentor.earnings.tsx`
- `frontend/src/routes/mentor.index.tsx`
- `frontend/src/routes/mentor.profile.tsx`
- `frontend/src/routes/mentor.reviews.tsx`
- `frontend/src/routes/mentor.sessions.tsx`
- `frontend/src/routes/mentor.settings.tsx`
- `frontend/src/routes/mentor.students.tsx`
- `frontend/src/routes/mentors.$id.tsx`
- `frontend/src/routes/mentors.index.tsx`
- `frontend/src/routes/messages.tsx`
- `frontend/src/routes/notifications.tsx`
- `frontend/src/routes/profile.settings.tsx`
- `frontend/src/routes/record.tsx`
- `frontend/src/routes/reset-password.tsx`
- `frontend/src/routes/signup.tsx`
- `frontend/src/routes/summaries.$id.tsx`
- `frontend/src/components/app/PeerMessages.tsx`
- `frontend/src/components/app/ShareByUsername.tsx`
- `frontend/src/components/app/ShowEmailSetting.tsx`
- `frontend/src/components/app/UsernamePrompt.tsx`
- `frontend/src/components/app/UsernameSetting.tsx`
- `frontend/src/components/mentor/AvailabilitySummaryCard.tsx`
- `frontend/src/components/ui/password-input.tsx`
- `frontend/src/components/ui/safe-markdown.tsx`
- `frontend/src/lib/message-unread.ts`
- `frontend/src/lib/session-phase.ts`
- `frontend/src/routes/shared.tsx`

### E2E specs and live scripts (9)

- `e2e/live/lib.mjs`
- `e2e/live/p3-stripe.mjs`
- `e2e/live/p3-sweep.mjs`
- `e2e/live/p3-ws.mjs`
- `e2e/specs/feedback-pass3.spec.ts`
- `e2e/specs/feedback-pass4.spec.ts`
- `e2e/specs/feedback-pass5.spec.ts`
- `e2e/specs/feedback-pass7.spec.ts`
- `e2e/specs/feedback-pass8.spec.ts`

### Docs, audit, deploy scripts (46)

- `AGENTS.md`
- `docs/PROJECT_MEMORY.md`
- `docs/TALIMI_PROJECT_PROGRESS.md`
- `docs/Talimi_Project_Status.xlsx`
- `deploy/windows/Measure-Capacity.ps1`
- `docs/qa/AI-QUALITY-IMPROVEMENT-PLAN.md`
- `docs/qa/CAPACITY-ASSESSMENT-2026-12-14.md`
- `docs/qa/CLIENT-FEEDBACK-2026-12-13-ANALYSIS.md`
- `docs/qa/CLIENT-FEEDBACK-2026-12-13-TRACKER.csv`
- `docs/qa/LIVE-ACCEPTANCE-REPORT.md`
- `docs/qa/client-feedback-2026-12/AI-SUMMARY-QUALITY.md`
- `docs/qa/client-feedback-2026-12/CLAUDE-MASTER-EXECUTION.md`
- `docs/qa/client-feedback-2026-12/DECISIONS-AND-BLOCKERS.md`
- `docs/qa/client-feedback-2026-12/EXECUTION-STATUS.md`
- `docs/qa/client-feedback-2026-12/FEEDBACK-106-STATUS-2026-12-18.csv`
- `docs/qa/client-feedback-2026-12/MASTER-FEEDBACK-TRACKER.md`
- `docs/qa/client-feedback-2026-12/PROVIDER-FEEDBACK.md`
- `docs/qa/client-feedback-2026-12/STUDENT-FEEDBACK.md`
- `docs/qa/client-feedback-2026-12/feedbacks/__MACOSX/feedbacks/._Lecture-Clean.zip`
- `docs/qa/client-feedback-2026-12/feedbacks/__MACOSX/feedbacks/._Lecture-Studio.zip`
- `docs/qa/client-feedback-2026-12/feedbacks/__MACOSX/feedbacks/._README.md`
- `docs/qa/client-feedback-2026-12/feedbacks/__MACOSX/feedbacks/._lecture.m4a`
- `docs/qa/client-feedback-2026-12/feedbacks/__MACOSX/feedbacks/._results`
- `docs/qa/client-feedback-2026-12/feedbacks/__MACOSX/feedbacks/results/._Comparison-he.md`
- `docs/qa/client-feedback-2026-12/feedbacks/__MACOSX/feedbacks/results/._Flashcards.csv`
- `docs/qa/client-feedback-2026-12/feedbacks/__MACOSX/feedbacks/results/._Reading-map.txt`
- `docs/qa/client-feedback-2026-12/feedbacks/__MACOSX/feedbacks/results/._Review.pdf`
- `docs/qa/client-feedback-2026-12/feedbacks/__MACOSX/feedbacks/results/._Study-guide.docx`
- `docs/qa/client-feedback-2026-12/feedbacks/__MACOSX/feedbacks/results/._Study-guide.html`
- `docs/qa/client-feedback-2026-12/feedbacks/__MACOSX/feedbacks/results/._Study-guide.pdf`
- `docs/qa/client-feedback-2026-12/feedbacks/__MACOSX/feedbacks/results/._checks.json`
- `docs/qa/client-feedback-2026-12/feedbacks/__MACOSX/feedbacks/results/._edition.json`
- `docs/qa/client-feedback-2026-12/feedbacks/feedbacks/Lecture-Clean.zip`
- `docs/qa/client-feedback-2026-12/feedbacks/feedbacks/Lecture-Studio.zip`
- `docs/qa/client-feedback-2026-12/feedbacks/feedbacks/README.md`
- `docs/qa/client-feedback-2026-12/feedbacks/feedbacks/lecture.m4a`
- `docs/qa/client-feedback-2026-12/feedbacks/feedbacks/results/Comparison-he.md`
- `docs/qa/client-feedback-2026-12/feedbacks/feedbacks/results/Flashcards.csv`
- `docs/qa/client-feedback-2026-12/feedbacks/feedbacks/results/Reading-map.txt`
- `docs/qa/client-feedback-2026-12/feedbacks/feedbacks/results/Review.pdf`
- `docs/qa/client-feedback-2026-12/feedbacks/feedbacks/results/Study-guide.docx`
- `docs/qa/client-feedback-2026-12/feedbacks/feedbacks/results/Study-guide.html`
- `docs/qa/client-feedback-2026-12/feedbacks/feedbacks/results/Study-guide.pdf`
- `docs/qa/client-feedback-2026-12/feedbacks/feedbacks/results/checks.json`
- `docs/qa/client-feedback-2026-12/feedbacks/feedbacks/results/edition.json`
- `docs/release/RELEASE-D01-PROVIDER-PLAN-2026-12-14.md`

## 12. Suggested commit message

```
feat: client feedback batch 1 (usernames, peer messaging, Ask Talimi edits, mPDF export, provider fixes)

- Student/provider feedback fixes across community, messages, sessions, earnings, RTL and mobile
- Usernames, message requests, view-only summary sharing, student directory removed
- Ask Talimi: persisted title edits with undo, selection actions, material/general answer source
- mPDF export for Hebrew/Arabic, safe Markdown renderer, diagram rendering
- Summary pipeline, timestamps, review/repair, study materials (all OFF by default)
- 6 additive migrations (see docs/release/STAGING-RELEASE-FEEDBACK-2026-12-18.md)

Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
```
