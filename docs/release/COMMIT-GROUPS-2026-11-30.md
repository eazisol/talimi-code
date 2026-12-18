# Proposed commit groups, 2026-11-30 (NOT committed; owner approval required)

Branch: `staging`, base `e3a071c` (= `origin/staging`). Nothing below has been staged, committed or pushed. Review `git diff` per group first.
**20 groups in total** (1-8 first table; 9-13; 14-17; 18-19; 20). The file name keeps its creation date (2026-11-30); the content is current to 2026-12-01. Every changed file is mapped to its group(s) in `COMMIT-GROUPS-2026-12-01-FILES.csv` (250 files incl. the committable sanitized `audit/` files; the 16 scratch scripts under `e2e/live/` are ignored via `e2e/live/.gitignore` and no longer listed; see `STAGING-DEPLOYMENT-PREPARATION-2026-12-01.md` §4b).
`backend/.env`, `.env.local` and `e2e/live/.work/` (QA accounts, generated media) are never part of any commit.

| # | Commit message | Paths |
|---|---|---|
| 1 | fix: LB-01 free plan highlights command | `backend/app/Console/Commands/SyncFreePlanHighlights.php`, `backend/tests/Feature/SyncFreePlanHighlightsTest.php` |
| 2 | fix: LB-02 Gemini interactive timeout | `backend/app/Services/GeminiService.php`, `backend/config/services.php`, `backend/tests/Feature/GeminiInteractiveTimeoutTest.php` |
| 3 | fix: LB-04 realtime transports (pusher-js failed with wss-only) | `frontend/src/lib/realtime.ts` |
| 4 | feat: provider->student rating and private anonymous feedback with admin complaint management | migrations `2026_11_30_100000`, `2026_11_30_100100`; `StudentRating`, `PlatformFeedback` models; `StudentRatingController`, `PlatformFeedbackController`; `config/ratings.php`; `routes/api.php`; tests `StudentRatingTest`, `PlatformFeedbackTest`; frontend `PlatformFeedbackPanel`, `PrivateFeedbackDialog`, `admin.feedbacks.tsx`, `mentor.sessions.tsx`, `sessions.tsx`, `sessions-api.ts`, `mentor-b5.ts`, `admin-content.ts` |
| 5 | feat: configurable commission calculation, admin setting and audit history | migration `2026_11_30_100300`; `CommissionSetting`, `CommissionCalculator`, `AdminCommissionController`, `MentorEarningsController`; `config/commission.php`; tests `CommissionCalculatorTest`, `AdminCommissionTest`; frontend `CommissionSettingsCard`, `admin.orders.tsx` |
| 6 | feat: proactive assistant insights, recommendations and preferences | migrations `2026_11_30_100200`, `2026_11_30_100400`; `AssistantInsights`, `AssistantInsightsController`, `AssistantRecommendationPreferenceController`, `AssistantRecommendationPreference`, `MentorProfile`, `MentorProfileController`; `config/assistant_matching.php`; tests `AssistantInsightsTest`, `AssistantRecommendationPreferencesTest`; frontend `AssistantInsightsCard`, `dashboard.tsx` |
| 7 | test: live acceptance harness, MySQL upgrade check and regression tests | `e2e/live/*.mjs` (without `.work/`), `deploy/scripts/mysql-upgrade-five.sh`, `e2e/specs/unit-frontend-lib.spec.ts`, `e2e/specs/i18n-all-pages.spec.ts`, `e2e/specs/b5-flow-student-day.spec.ts`, `.gitignore` |
| 8 | docs: scope lock, trackers, release package | `AGENTS.md`, `docs/**` (incl. FINAL-RELEASE-READINESS-2026-11-30.md), `docs/Talimi_Project_Status.xlsx`; the `audit/remediation/**` reports if that folder is tracked |

`routes/api.php` and `admin-content.ts` / `sessions-api.ts` / `mentor-b5.ts` carry hunks for several groups; commit them with group 4 and note it, or use `git add -p` to split.

## Addendum 2026-12-01 (additional groups)

| # | Commit message | Paths |
|---|---|---|
| 9 | feat: chat message packages for paid offers | migration `2026_12_01_100000`; `ChatMessagePackage`, `ChatPackageService`, `config/chat_packages.php`; changes in `ChatOffer`, `ChatOfferService`, `ChatOfferController`, `ChatOfferResource`, `MessageController`; test `ChatMessagePackageTest`; frontend `offers-api.ts`, `ProviderOfferDialogs.tsx`, `ChatOfferCard.tsx`, `chat-offers.ts` |
| 10 | feat: per-student assistant reminder/recommendation frequency | migration `2026_12_01_100100`; `AssistantInsights`, `AssistantRecommendationPreference(+Controller)`; `AssistantInsightsCard.tsx`; tests in `AssistantRecommendationPreferencesTest` |
| 11 | fix: client QA P0 (C-01, C-03, C-04, C-07, C-08) | `MentorProfileController`, `AdminController`, migration `2026_12_01_100200`, `AdminAuditLog`; tests `ProviderSignupPricesTest`, `AdminPlanChangeTest`; frontend `signup.tsx`, `PeopleAdmin(.Live).tsx`, `admin-api.ts`, `AskAiPanel.tsx`, `index.tsx`, `about.tsx`, `i18n.tsx`, `auth.ts` |
| 12 | change: ratings visible to authorized providers only; feedback author kept for admins | `StudentRatingController`, `PlatformFeedbackController`, tests, `PrivateFeedbackDialog.tsx`, `PlatformFeedbackPanel.tsx`, `mentor.sessions.tsx`; `config/ratings.php` deleted |
| 13 | docs: client QA tracker and decisions | `audit/remediation/scope-lock-2026-11-30/client-qa-tracker-2026-12-01.csv`, `AGENTS.md`, `docs/**` |

## Addendum 2026-12-01 (groups 14-17)

| # | Commit message | Paths |
|---|---|---|
| 14 | fix: client QA batch (B-01..B-47, T-xx) | `frontend/src/routes/{signup,login,dashboard,sessions,mentor.sessions,mentor.index,mentor.earnings,mentors.$id,profile.*,admin.index,contact}.tsx`, `lib/{countries,language-names,first-visit,use-has-blog}.ts`, `components/ui/language-select.tsx`, i18n files, `WeeklyGoal`, `StudyActivityService`, `MentorEarningsController`, `ChatOfferService`, `PlanResource`, tests `SessionB4Test`, `B11DashboardTimezoneTest`, `DashboardProgressTest`, `PlanHighlightsSyncTest` |
| 15 | feat: suspension reason/end date, approval checklist, support-access trace | migration `2026_12_01_100300`, `User`, `AdminController`, `AdminMentorController`, `SecurityLogController`, `NotificationService`, `MentorVerificationQueue.tsx`, `PeopleAdmin.tsx`, `profile.settings.tsx`, test `AdminModerationTest` |
| 16 | feat: contact form and admin inbox | migration `2026_12_01_100400`, `ContactMessage(+Controller)`, `ContactMessagesPanel.tsx`, `contact.tsx`, `.env.example`, test `ContactMessageTest` |
| 17 | feat: integration configuration center (guides, copyable dynamic URLs, secure token, nine-state status) | `backend/app/Integrations/Guide/*`, `IntegrationStatusResolver`, `IntegrationManager`, `AdminIntegrationController`, routes, `GuidePanel.tsx`, `IntegrationPanel.tsx`, `integrations-api.ts`, `i18n/integrations.ts`, tests `IntegrationGuideTest`, `e2e/specs/dec1-new-ui.spec.ts`, docs |

## Addendum 2026-12-01 final (groups 18–19; group 20 follows)

| # | Commit message | Paths |
|---|---|---|
| 18 | feat: integration functional testing center (Drive import_file, WhatsApp summary_generation, Reverb websocket CDP) | `FunctionalTestRunner`, provider `functionalTests`/`runFunctional`, `IntegrationBrowserTestController`, `IntegrationReverbTest` + channel `integration.reverb-test.{id}`, `FunctionalTests.tsx`, `e2e/run-all.mjs` (`E2E_REVERB`), `e2e/specs/dec1-*.spec.ts`, Integration* tests, `MessageCatalog`, docs/integrations |
| 19 | chore: security gate C0 — disable Vercel Git deploy on staging | `frontend/vercel.json` (`deploymentEnabled.staging=false`) |

## Addendum 2026-12-01 A-to-Z regression fixes (group 20)

| # | Commit message | Paths |
|---|---|---|
| 20 | test/fix: final A-to-Z regression (i18n ICU, HE planner, ask-first, 429 retries) | `frontend/src/lib/i18n-app.ts` (AR/HE shell plurals); `e2e/specs/{b11-planner-reminders,b5-mentor-social,i18n-parity,lang-matrix,b5-flow-student-day}.spec.ts`; evidence `audit/remediation/regression-2026-12-01/`; readiness `docs/release/FINAL-RELEASE-READINESS-2026-12-01.md`, `DEPLOYMENT-PACKAGE` section 14, `TALIMI_PROJECT_PROGRESS.md`, `PROJECT_MEMORY.md` |

## Addendum 2026-12-02 (group 21 - Admin Integrations UX final)

| # | Commit message | Paths |
|---|---|---|
| 21 | ui: compact Admin Integrations UX and purpose-specific provider links | `frontend/src/components/admin/integrations/{IntegrationPanel,GuidePanel,FunctionalTests,SchemaForm}.tsx`; `frontend/src/lib/i18n/integrations.ts`; `frontend/src/lib/integrations-api.ts`; `backend/app/Integrations/Guide/{ProviderGuides,MessageCatalog}.php`; `backend/app/Integrations/Services/IntegrationStatusResolver.php`; `backend/app/Integrations/Providers/{SmtpProvider,WebXceedProvider}.php`; `backend/tests/Feature/Integrations/IntegrationTranslationTest.php`; `e2e/specs/{dec1-new-ui,admin-integrations,integrations-ux-screenshots}.spec.ts`; evidence `audit/remediation/integrations-ux-2026-12-02/`; docs `DEPLOYMENT-PACKAGE` section 16, staging addendum, progress, memory |

Owner-approved for local commit. Owner pushes and deploys manually. No automatic push/deploy from agents.