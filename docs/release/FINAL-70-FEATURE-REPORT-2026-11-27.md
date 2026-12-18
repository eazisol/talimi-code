# Final 70-feature report: development vs acceptance (2026-11-27)

Local tree, not committed, not deployed, nothing live verified on this tree. Original requirement text = the client workbook
(`docs/Talimi_Project_Status.xlsx`, sheet "Feature Status", unchanged) plus the feature name. "Previous" = status on 2026-11-26.
Development and acceptance are tracked separately. Categories: A dev incomplete, B implemented but local testing incomplete,
C locally complete / deployment pending, D needs live provider verification, E needs client credentials or decision, F needs infrastructure approval.

## Totals

| Measure | Count |
|---|---|
| In scope / out of scope | 68 / 2 (#64 payments, #70 student levels) |
| **Development complete (nothing independently achievable left)** | **68 / 68** |
| of which still needing a client decision or client-supplied asset to be accepted (category E) | 15 |
| Status (tracker definition: acceptance criteria met locally) | 47 Complete / 12 Partial / 2 Needs Live Test / 7 Blocked / 0 Missing / 2 Out of scope |
| Complete as share of 70 / of 68 in scope | 47/70 = 67.1% / 47/68 = 69.1% |
| Awaiting deployment (category C) | 60 |
| Awaiting live provider verification (category D) | 15 |
| Needing infrastructure approval (category F) | 3 (#34 Reverb, #66, #68) |
| Live verified on an earlier deployed build (PASS) | 22 (to re-verify after this tree is deployed) |

Development moved this round: private summary images (signed URLs), account-deletion modes (#5), Drive import tests (#62), harness forcing payments off.
Statuses did not change: every remaining Partial/Needs Live/Blocked item now waits on deployment, live verification, a client decision/asset or infrastructure approval.

## Features

### #1 Register / login / logout

| | |
|---|---|
| Area / original requirement | Auth & Accounts. Workbook note: Laravel Sanctum + frontend flows |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Register, login, logout, lockout/throttle, suspended-account refusal, Sanctum tokens |
| Development state | Complete |
| Automated test evidence | AuthAndAdminAccessTest, B7SuspendedAccessTest, B5AccountSecurityTest; e2e auth.spec, b5-flow-guest |
| Live verification | Live PASS (QA student sign-up UI; mentor/admin login; lockout 429) |
| Acceptance | Live verified (on an earlier deployed build; re-verify after deploying this tree) |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy; none else |
| External dependencies | - |

### #2 Onboarding flow

| | |
|---|---|
| Area / original requirement | Auth & Accounts. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Onboarding wizard (student), college/major/year |
| Development state | Complete |
| Automated test evidence | B5AccountProfileTest; e2e b5-account-flow, auth.spec |
| Live verification | Live PASS (QA student sign-up -> onboarding UI) |
| Acceptance | Live verified (on an earlier deployed build; re-verify after deploying this tree) |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Client field list for onboarding mapping (CM-B6-08/09) is a separate meeting item |
| External dependencies | Client field list (meeting item) |

### #3 Forgot / reset password

| | |
|---|---|
| Area / original requirement | Auth & Accounts. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Forgot/reset password, mail queued after the response, throttled |
| Development state | Complete |
| Automated test evidence | PasswordResetTest, PasswordResetQueuedTest, B7PasswordResetEmailTest; e2e password-reset.spec |
| Live verification | Live: reset mail took 16.6 s inline (SMTP unreachable) on the deployed build; real delivery unverified |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending; D:needs live provider verification |
| Exact remaining work | Live: real SMTP/WebXceed mail delivery |
| External dependencies | SMTP or WebXceed credentials on staging (already configured per owner) |

### #4 Google OAuth sign-in

| | |
|---|---|
| Area / original requirement | Auth & Accounts. Workbook note: Socialite |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Needs Live Test / Blocked / **Blocked** |
| Development completed | Google sign-in/sign-up with one-time code, verified email only, state cache, scopes read from the token response; StrictMode double-confirm bug fixed |
| Development state | Complete (decision/asset pending where noted) |
| Automated test evidence | B5GoogleSignInTest, GoogleSignupTest; e2e b5-google-flows (sign-in x4) green |
| Live verification | Live FAIL 23 Nov (CA bundle); owner reports fixed, not independently verified |
| Acceptance | Blocked (external): not live verified |
| Remaining categories | D:needs live provider verification; E:needs client credentials or decision |
| Exact remaining work | Independent live sign-in on staging (23 Nov failure was the server CA bundle; owner reports fixed) |
| External dependencies | Google Cloud OAuth client + consent test user; server CA bundle |

### #5 Profile edit, password change, avatar, delete account

| | |
|---|---|
| Area / original requirement | Auth & Accounts. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Partial / Partial / **Partial** |
| Development completed | Profile edit, password change, avatar upload/replace, JSON export, account deletion with two modes: suspend (default) or anonymize (erases PII + uploads), set by ACCOUNT_DELETION_MODE |
| Development state | Complete (decision/asset pending where noted) |
| Automated test evidence | B5AccountProfileTest, B5AccountSecurityTest, AccountDeletionTest (new, 3); e2e b5-account-flow, b5-account-i18n |
| Live verification | Partial (staging, mostly API-level) |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending; E:needs client credentials or decision |
| Exact remaining work | Client decision: what 'delete account' means (suspend vs anonymize); then set ACCOUNT_DELETION_MODE. Live check of profile/password/avatar UI |
| External dependencies | Client decision |

### #6 Student verification (proof upload + admin review)

| | |
|---|---|
| Area / original requirement | Auth & Accounts. Workbook note: Pricing $25 / $20 verified |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Student verification: proof upload, admin approve/reject |
| Development state | Complete |
| Automated test evidence | B5AdminEducationTest; e2e b5-admin-journeys |
| Live verification | Live PASS (QA student proof upload -> admin approve -> approved); reject path not yet run |
| Acceptance | Live verified (on an earlier deployed build; re-verify after deploying this tree) |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #7 Audio/video upload + processing pipeline

| | |
|---|---|
| Area / original requirement | Recordings & Summaries. Workbook note: Queue worker |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Needs Live Test / Needs Live Test / **Needs Live Test** |
| Development completed | Chunked/standard upload, size/duration caps, processing job, retry, stalled recovery, video converted to MP3 in the browser (the server needs no ffmpeg) |
| Development state | Complete |
| Automated test evidence | RecordingUploadHardeningTest, ChunkedLectureUploadTest, LectureProcessingTest, LectureFailureRetryTest, LectureRetryTest, B7LectureFailureSafetyTest; e2e recordings-pipeline, flow-recording-ai, b5-video-to-mp3 |
| Live verification | Live PASS (45 s WAV upload -> transcript -> summary ~65 s); large video / ffmpeg host not tested |
| Acceptance | Live verified (on an earlier deployed build; re-verify after deploying this tree) |
| Remaining categories | C:locally complete, deployment pending; D:needs live provider verification |
| Exact remaining work | Live: large video upload and failure cases on staging (no ffmpeg needed on the worker host) |
| External dependencies | Staging run |

### #8 AI summary generation

| | |
|---|---|
| Area / original requirement | Recordings & Summaries. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Needs Live Test / Complete / **Complete** |
| Development completed | Gemini summarisation with fallback models, retry, safe failure reasons, per-feature provider routing |
| Development state | Complete |
| Automated test evidence | GeminiServiceTest, B7GeminiRetryAndConfigTest, B11GeminiWiringTest, AiProviderResilienceTest; e2e ai-summary, flow-recording-ai (fake Gemini) |
| Live verification | Live PASS on staging (real Gemini, 24 Nov, deployed build); later duplicate-job/summary fixes not deployed |
| Acceptance | Live verified (on an earlier deployed build; re-verify after deploying this tree) |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Live already passed on the deployed build (24 Nov) |
| External dependencies | - |

### #9 Summary page (HTML, RTL, per-block direction)

| | |
|---|---|
| Area / original requirement | Recordings & Summaries. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Partial / **Partial** |
| Development completed | Rich summary page: sanitised HTML, nested math, tables, RTL/per-block direction, blank-body guard, editor with undo/redo, PDF export; summary images now private (signed URLs) |
| Development state | Complete (decision/asset pending where noted) |
| Automated test evidence | SummaryRichTextTest, MarkdownMathTest, B4SummaryEditorTest, SummaryImagePrivacyTest, SummaryImageAccessTest (new, 8); e2e summary-display-regression, b4-summary-editor |
| Live verification | Live: 17/18 hard reloads PASS on the deployed build (3/7 blank on 24 Nov); math/table/PDF-footer fixes local only |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending; D:needs live provider verification; E:needs client credentials or decision |
| Exact remaining work | Deploy local fixes, re-run 20 hard reloads + a table summary + a PDF on staging; production frontend domain for the PDF footer; run summaries:privatize-images --apply after deploy |
| External dependencies | Client: production frontend domain |

### #10 Beautify / clean markdown

| | |
|---|---|
| Area / original requirement | Recordings & Summaries. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Partial / Partial / **Partial** |
| Development completed | Client-side Beautify / Markdown clean-up (no AI call) |
| Development state | Complete (decision/asset pending where noted) |
| Automated test evidence | e2e ai-summary ('beautify is client-only'), SummaryRichTextTest |
| Live verification | Not tested |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending; E:needs client credentials or decision |
| Exact remaining work | Client decision: is a server/AI Beautify expected, or is client-side clean-up enough |
| External dependencies | Client decision |

### #11 Mobile-friendly summary layout

| | |
|---|---|
| Area / original requirement | Recordings & Summaries. Workbook note: Tables/images constrained |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Partial / Partial / **Partial** |
| Development completed | Mobile summary layout (tables scroll, no horizontal overflow at 375px), editor toolbar on phones |
| Development state | Complete |
| Automated test evidence | e2e ai-summary (phone EN/AR), b5-dashboard-overflow, mobile-rtl |
| Live verification | Not tested |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending; D:needs live provider verification |
| Exact remaining work | Live check at 375/390/768 after deploy; client decision on tables for old summaries |
| External dependencies | Client decision (tables for old summaries) |

### #12 Ask AI on summary

| | |
|---|---|
| Area / original requirement | Recordings & Summaries. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Needs Live Test / Complete / **Complete** |
| Development completed | Ask AI as a persistent side panel with threads, rewrite and graph modes, saved history; history-load race fixed |
| Development state | Complete |
| Automated test evidence | AskAiChatPanelTest, SummaryAiHistoryTest; e2e b3-ask-ai-panel, ai-summary, b5-ai-study |
| Live verification | Live PASS API (Ask AI 200, grounded answer, 24 Nov) |
| Acceptance | Live verified (on an earlier deployed build; re-verify after deploying this tree) |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Live passed (24 Nov, old dialog build); re-verify the panel after deploy |
| External dependencies | - |

### #13 Question generation from summary

| | |
|---|---|
| Area / original requirement | Recordings & Summaries. Workbook note: Includes 429 backoff |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Needs Live Test / Complete / **Complete** |
| Development completed | Quiz generation from a summary, import validation, quiz runner |
| Development state | Complete |
| Automated test evidence | QuizGenerationTest, B7QuizImportValidationTest; e2e b5-ai-study |
| Live verification | Live PASS API (quiz 201, 3 questions, 24 Nov); quiz list count fix local only |
| Acceptance | Live verified (on an earlier deployed build; re-verify after deploying this tree) |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Re-verify after deploy |
| External dependencies | - |

### #14 New course/folder appears in Summaries filter

| | |
|---|---|
| Area / original requirement | Recordings & Summaries. Workbook note: Cache not invalidated |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Course/folder created elsewhere appears in the Summaries filter |
| Development state | Complete |
| Automated test evidence | e2e summaries-filter |
| Live verification | Not tested |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #15 Free plan 120-minute monthly cap

| | |
|---|---|
| Area / original requirement | Recordings & Summaries. Workbook note: No server-side enforcement |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Partial / Partial / **Partial** |
| Development completed | Monthly minutes ledger (flag LECTURE_MONTHLY_MINUTES_ENABLED, default OFF), plan allowance, MONTHLY_MINUTES_EXCEEDED answer |
| Development state | Complete (decision/asset pending where noted) |
| Automated test evidence | RecordingUploadHardeningTest (ledger cases) |
| Live verification | Not tested |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending; E:needs client credentials or decision |
| Exact remaining work | Client decision to enable the ledger; then enable on staging and live-verify |
| External dependencies | Client decision (enable flag) |

### #16 Video to MP3 client conversion (65MB)

| | |
|---|---|
| Area / original requirement | Recordings & Summaries. Workbook note: ffmpeg.wasm not added |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | In-browser video to MP3 conversion up to the size cap, cancel, retry |
| Development state | Complete |
| Automated test evidence | e2e b5-video-to-mp3, unit-frontend-lib |
| Live verification | Not tested |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Needs the ffmpeg core from a CDN at run time (spec skips offline) |
| External dependencies | Internet access to the CDN |

### #17 Warn on logout / tab close during upload

| | |
|---|---|
| Area / original requirement | Recordings & Summaries. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Warning on logout / tab close while an upload runs |
| Development state | Complete |
| Automated test evidence | e2e recordings-pipeline, b5-flow-student-day |
| Live verification | Not tested |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #18 Dedicated Courses page (CRUD, colors, links)

| | |
|---|---|
| Area / original requirement | Courses & Books. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Courses page: CRUD, colours, links |
| Development state | Complete |
| Automated test evidence | CrossUserOwnershipTest, BookCourseOwnershipTest; e2e books, b5-study-library |
| Live verification | Partial (staging, mostly API-level) |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #19 Book upload (title + PDF/EPUB), signed download

| | |
|---|---|
| Area / original requirement | Courses & Books. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Book upload (PDF/EPUB) with signed expiring download |
| Development state | Complete |
| Automated test evidence | BookCourseOwnershipTest; e2e books, b5-study-library |
| Live verification | Live PASS (QA PDF upload, listed at once, signed download 200 application/pdf) |
| Acceptance | Live verified (on an earlier deployed build; re-verify after deploying this tree) |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #20 Book drag & drop upload

| | |
|---|---|
| Area / original requirement | Courses & Books. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Drag and drop book upload |
| Development state | Complete |
| Automated test evidence | e2e books |
| Live verification | Not tested |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #21 'Other' language free-text on books

| | |
|---|---|
| Area / original requirement | Courses & Books. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | 'Other' language free text on books |
| Development state | Complete |
| Automated test evidence | BookLanguageTest; e2e books-language |
| Live verification | Not tested |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #22 New book appears in My Books immediately

| | |
|---|---|
| Area / original requirement | Courses & Books. Workbook note: Missing refetch |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | New book listed immediately |
| Development state | Complete |
| Automated test evidence | e2e books, b5-flow-student-day |
| Live verification | Live PASS (new book listed immediately) |
| Acceptance | Live verified (on an earlier deployed build; re-verify after deploying this tree) |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #23 Flashcards CRUD + folder/book indexing

| | |
|---|---|
| Area / original requirement | Study Tools. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Flashcards CRUD, folder/book indexing, deep link ?deck= (tab bug fixed) |
| Development state | Complete |
| Automated test evidence | FolderItemTest, B5StudyTest; e2e b5-study-library, b2-study-workspace, b5-flow-student-day |
| Live verification | Live PASS UI (flashcard deck opens 1/9) |
| Acceptance | Live verified (on an earlier deployed build; re-verify after deploying this tree) |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #24 Spaced repetition (SRS)

| | |
|---|---|
| Area / original requirement | Study Tools. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Spaced repetition (due, review, stats) |
| Development state | Complete |
| Automated test evidence | B5StudyTest; e2e b5-study-library |
| Live verification | Live PASS API (due/stats/review 200) |
| Acceptance | Live verified (on an earlier deployed build; re-verify after deploying this tree) |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #25 Glossary CRUD + AI generation

| | |
|---|---|
| Area / original requirement | Study Tools. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Needs Live Test / Complete / **Complete** |
| Development completed | Glossary CRUD and AI generation |
| Development state | Complete |
| Automated test evidence | B5AiAuthorizationTest, AiEndpointsAuthorizationTest; e2e b5-ai-study |
| Live verification | Live PASS API (AI generate stored 3+ terms) |
| Acceptance | Live verified (on an earlier deployed build; re-verify after deploying this tree) |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Re-verify after deploy |
| External dependencies | - |

### #26 Public sharing tokens

| | |
|---|---|
| Area / original requirement | Study Tools. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Public share tokens with expiry, archive, signed image links for shared summaries |
| Development state | Complete |
| Automated test evidence | SessionShareLinkTest, B7PublicShareArchiveTest, SummaryImageAccessTest; e2e b5-study-share |
| Live verification | Partial (staging, mostly API-level) |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #27 Forum threads, replies, reactions

| | |
|---|---|
| Area / original requirement | Community. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Forum threads, replies, reactions |
| Development state | Complete |
| Automated test evidence | CommunityB4Test; e2e community-moderation, community-lang-mobile |
| Live verification | Live PASS UI (create/reply/like/delete); mentor Community menu leak confirmed on deployed build (fix local) |
| Acceptance | Live verified (on an earlier deployed build; re-verify after deploying this tree) |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #28 Reporting + admin moderation queue

| | |
|---|---|
| Area / original requirement | Community. Workbook note: End-to-end flow unverified |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Reporting + admin moderation queue (dashboard queue now localised EN/AR/HE) |
| Development state | Complete |
| Automated test evidence | ForumModerationTest; e2e flow-forum-moderation, b5-flow-admin-moderation, admin-moderation-i18n |
| Live verification | Partial (staging, mostly API-level) |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #29 Mentor badge on forum posts

| | |
|---|---|
| Area / original requirement | Community. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Mentor badge on forum posts |
| Development state | Complete |
| Automated test evidence | CommunityB4Test |
| Live verification | Not tested |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #30 Mentor profiles & availability

| | |
|---|---|
| Area / original requirement | Mentors & Sessions. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Mentor profiles, availability, wizard |
| Development state | Complete |
| Automated test evidence | B5MentorTest, MentorMarketplaceB4Test; e2e b5-mentor-wizard, b5-mentor-availability |
| Live verification | Partial (staging, mostly API-level) |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #31 Timezone-aware slots + exceptions

| | |
|---|---|
| Area / original requirement | Mentors & Sessions. Workbook note: Asia/Jerusalem default |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Timezone-aware slots and exceptions |
| Development state | Complete |
| Automated test evidence | CalendarTimeZoneTest, CalendarDstB4Test, SessionB4Test |
| Live verification | Partial (staging, mostly API-level) |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #32 Booking & live sessions

| | |
|---|---|
| Area / original requirement | Mentors & Sessions. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Partial / **Partial** |
| Development completed | Booking with a unique slot lock and row lock (no double booking), accept/decline/cancel/complete, future-session completion refused (422), timezone labels |
| Development state | Complete |
| Automated test evidence | SessionB4Test, MarketplaceHardeningTest; e2e flow-booking, b5-mentor-sessions, b5-flow-mentor-student, sessions-b4 |
| Live verification | Live PASS booking -> accept -> complete -> review chain on the deployed build; timezone label + future-completion rule local only |
| Acceptance | Live verified (on an earlier deployed build; re-verify after deploying this tree) |
| Remaining categories | C:locally complete, deployment pending; D:needs live provider verification |
| Exact remaining work | Deploy; live booking chain with QA accounts; MySQL concurrency check (disposable MySQL needed) |
| External dependencies | Staging; a disposable MySQL |

### #33 Reviews

| | |
|---|---|
| Area / original requirement | Mentors & Sessions. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Partial / **Partial** |
| Development completed | Review submit/edit, tags, mentor Report, admin publish/archive moderation |
| Development state | Complete |
| Automated test evidence | SessionReviewTagsTest, SessionB4Test; e2e b5-mentor-sessions, b5-flow-mentor-student |
| Live verification | Live PASS review submit on the deployed build; tags persistence fix local only |
| Acceptance | Live verified (on an earlier deployed build; re-verify after deploying this tree) |
| Remaining categories | C:locally complete, deployment pending; D:needs live provider verification |
| Exact remaining work | Deploy review-tags fix; live-verify tags, Report, admin moderation, public mentor page |
| External dependencies | Staging |

### #34 Real-time messaging (long polling)

| | |
|---|---|
| Area / original requirement | Mentors & Sessions. Workbook note: Read receipts, auto-scroll |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Partial / Partial / **Partial** |
| Development completed | Long-poll messaging, optional Reverb broadcast, chat-start restriction flag (MESSAGING_RESTRICT_NEW_CONVERSATIONS), rate limit |
| Development state | Complete (decision/asset pending where noted) |
| Automated test evidence | B12MessageThrottleTest, B7RealtimeChannelAuthTest, B11ReverbConfigTest, QueueAndRealtimeConfigTest; e2e b10-messaging-hardening, flow-session-messaging, b12-message-throttle |
| Live verification | Live: send/receive works, broadcast fails (Reverb not proxied) |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending; E:needs client credentials or decision; F:needs infrastructure approval |
| Exact remaining work | Reverb process + IIS proxy rules + env + web VITE_REVERB_*; client decision on who may start a chat (flag exists); live broadcast check |
| External dependencies | Infrastructure approval; client decision |

### #35 Mentor earnings screens

| | |
|---|---|
| Area / original requirement | Mentors & Sessions. Workbook note: Live API, payouts pending payments |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Mentor earnings screens |
| Development state | Complete |
| Automated test evidence | B5MentorTest; e2e b5-mentor-dashboard |
| Live verification | Partial (staging, mostly API-level) |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #36 Mentor/provider onboarding submission

| | |
|---|---|
| Area / original requirement | Mentors & Sessions. Workbook note: UI only, no backend |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Provider onboarding wizard and submission |
| Development state | Complete |
| Automated test evidence | B5MentorTest; e2e b5-mentor-wizard |
| Live verification | Live PASS (QA mentor 5-step wizard -> in review -> reject with reason -> resubmit -> approve) |
| Acceptance | Live verified (on an earlier deployed build; re-verify after deploying this tree) |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #37 Provider plan entitlement gating

| | |
|---|---|
| Area / original requirement | Mentors & Sessions. Workbook note: Stub only |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Provider plan entitlement gating |
| Development state | Complete |
| Automated test evidence | ProviderEntitlementTest |
| Live verification | Live PASS (provider plan on -> listed in marketplace, mentor APIs unlocked) |
| Acceptance | Live verified (on an earlier deployed build; re-verify after deploying this tree) |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #38 Calendar page + weeks (Sun-Sat)

| | |
|---|---|
| Area / original requirement | Calendar. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Calendar page, Sun-Sat weeks |
| Development state | Complete |
| Automated test evidence | CalendarEventTest; e2e calendar-week, b11-dashboard-calendar |
| Live verification | Partial (staging, mostly API-level) |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #39 Google Calendar 2-way sync

| | |
|---|---|
| Area / original requirement | Calendar. Workbook note: Polling + background sync |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Needs Live Test / Blocked / **Blocked** |
| Development completed | Two-way Google Calendar sync via the shared OAuth client: confirm-link flow, idempotent push/pull, 429/410/revoked handling |
| Development state | Complete (decision/asset pending where noted) |
| Automated test evidence | GoogleCalendarSyncTest, CalendarTwoWaySyncTest, GoogleCalendarSyncFailureTest, B5GoogleCalendarJobsTest; e2e calendar-google (7/7), flow-calendar-google (fake Google) |
| Live verification | Not tested |
| Acceptance | Blocked (external): not live verified |
| Remaining categories | D:needs live provider verification; E:needs client credentials or decision |
| Exact remaining work | Live two-way sync on staging with no duplicates (incremental syncToken is a documented design decision, not implemented) |
| External dependencies | Google consent + test account + worker |

### #40 Timezone correctness (Asia/Jerusalem)

| | |
|---|---|
| Area / original requirement | Calendar. Workbook note: Fixed 3h shift |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Asia/Jerusalem timezone correctness |
| Development state | Complete |
| Automated test evidence | CalendarTimeZoneTest, B11DashboardTimezoneTest |
| Live verification | Not tested |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #41 Connect/disconnect in profile settings

| | |
|---|---|
| Area / original requirement | Calendar. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Needs Live Test / Blocked / **Blocked** |
| Development completed | Connect/disconnect/revoke Google from the profile settings and calendar card |
| Development state | Complete (decision/asset pending where noted) |
| Automated test evidence | CalendarGoogleB4Test; e2e calendar-google, b5-google-flows |
| Live verification | Not tested |
| Acceptance | Blocked (external): not live verified |
| Remaining categories | D:needs live provider verification; E:needs client credentials or decision |
| Exact remaining work | Live connect/disconnect/revoke |
| External dependencies | Google consent |

### #42 Admin dashboard on live data

| | |
|---|---|
| Area / original requirement | Admin. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Admin dashboard with live data, registry-driven integration health, localised moderation queue |
| Development state | Complete |
| Automated test evidence | AuthAndAdminAccessTest, IntegrationManagementTest; e2e b5-admin-journeys, admin-integrations |
| Live verification | Live PARTIAL (stats API 200) |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #43 Student verification queue

| | |
|---|---|
| Area / original requirement | Admin. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Student verification queue |
| Development state | Complete |
| Automated test evidence | B5AdminEducationTest; e2e b5-admin-journeys |
| Live verification | Live PASS UI (student verification approve in admin queue); queue layout/refresh fix local only |
| Acceptance | Live verified (on an earlier deployed build; re-verify after deploying this tree) |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #44 Student directory

| | |
|---|---|
| Area / original requirement | Admin. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Student directory |
| Development state | Complete |
| Automated test evidence | B5AdminEducationTest |
| Live verification | Partial (staging, mostly API-level) |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #45 Blog / marketing content

| | |
|---|---|
| Area / original requirement | Admin. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Blog / marketing content |
| Development state | Complete |
| Automated test evidence | B5AdminBlogTest |
| Live verification | Not tested |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #46 Provider application review

| | |
|---|---|
| Area / original requirement | Admin. Workbook note: Depends on onboarding backend |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Provider application review |
| Development state | Complete |
| Automated test evidence | B5MentorTest; e2e b5-admin-journeys |
| Live verification | Live PASS (admin reject with reason, approve; certificate view) |
| Acceptance | Live verified (on an earlier deployed build; re-verify after deploying this tree) |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #47 Mobile app-like navigation & safe areas

| | |
|---|---|
| Area / original requirement | App Shell & UX. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | App-like mobile navigation and safe areas |
| Development state | Complete |
| Automated test evidence | e2e b5-chat-overflow, mobile-rtl, lang-matrix |
| Live verification | Partial (staging, mostly API-level) |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #48 Assistant Bot (option tree)

| | |
|---|---|
| Area / original requirement | App Shell & UX. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Assistant bot option tree |
| Development state | Complete |
| Automated test evidence | ChatbotOptionsTest |
| Live verification | Not tested |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #49 Assistant free-text chat

| | |
|---|---|
| Area / original requirement | App Shell & UX. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Partial / Complete / **Complete** |
| Development completed | Assistant free-text chat |
| Development state | Complete |
| Automated test evidence | AssistantConversationTest, B9PlannerAssistantExportTest |
| Live verification | Live PASS API (assistant chat 200 via Gemini) |
| Acceptance | Live verified (on an earlier deployed build; re-verify after deploying this tree) |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Re-verify after deploy |
| External dependencies | - |

### #50 Issue reporting

| | |
|---|---|
| Area / original requirement | App Shell & UX. Workbook note: No /support/reports endpoint |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Issue reporting with screenshot |
| Development state | Complete |
| Automated test evidence | SupportReportTest |
| Live verification | Partial (staging, mostly API-level) |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #51 Branding: logo, favicon, icons page

| | |
|---|---|
| Area / original requirement | App Shell & UX. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Partial / Partial / **Partial** |
| Development completed | Fallback logo, favicons, icons page |
| Development state | Complete (decision/asset pending where noted) |
| Automated test evidence | e2e b5-branding |
| Live verification | Not tested |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending; E:needs client credentials or decision |
| Exact remaining work | Replace the fallback with the client's official logo/icon files and og:image; live check |
| External dependencies | Client-supplied brand assets |

### #52 Multi-language EN / AR / HE

| | |
|---|---|
| Area / original requirement | App Shell & UX. Workbook note: New strings added per feature |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Partial / Partial / **Partial** |
| Development completed | EN/AR/HE dictionaries (parity test), RTL, planner/notification/WhatsApp/admin/mentor strings; 114 integration + WhatsApp strings added |
| Development state | Complete (decision/asset pending where noted) |
| Automated test evidence | e2e i18n-parity, i18n-all-pages, lang-matrix, b5-admin-mentor-i18n, mobile-rtl, matrix-language |
| Live verification | Live PASS RTL (AR and HE dir=rtl, no horizontal scroll); native review pending; new AR/HE fixes local only |
| Acceptance | Live verified (on an earlier deployed build; re-verify after deploying this tree) |
| Remaining categories | C:locally complete, deployment pending; E:needs client credentials or decision |
| Exact remaining work | Native Arabic/Hebrew review; deploy translation fixes |
| External dependencies | Native reviewer |

### #53 Language selector polish

| | |
|---|---|
| Area / original requirement | App Shell & UX. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Language selector polish |
| Development state | Complete |
| Automated test evidence | e2e matrix-language, mobile-rtl |
| Live verification | Live PARTIAL (Hebrew/Arabic switch seen) |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #54 Global search

| | |
|---|---|
| Area / original requirement | App Shell & UX. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Global search |
| Development state | Complete |
| Automated test evidence | SearchTest |
| Live verification | Partial (staging, mostly API-level) |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #55 Layout & cards

| | |
|---|---|
| Area / original requirement | Dashboard. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Dashboard layout and cards |
| Development state | Complete |
| Automated test evidence | e2e b11-dashboard-calendar, b5-dashboard-overflow |
| Live verification | Partial (staging, mostly API-level) |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #56 Weekly goal (real data)

| | |
|---|---|
| Area / original requirement | Dashboard. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Weekly goal on real data |
| Development state | Complete |
| Automated test evidence | DashboardProgressTest, B7ReminderExtensionsTest |
| Live verification | Not tested |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #57 Study streak (real data)

| | |
|---|---|
| Area / original requirement | Dashboard. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Study streak on real data |
| Development state | Complete |
| Automated test evidence | DashboardProgressTest |
| Live verification | Not tested |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #58 Recent summaries / courses (real data)

| | |
|---|---|
| Area / original requirement | Dashboard. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Recent summaries/courses on real data |
| Development state | Complete |
| Automated test evidence | DashboardProgressTest |
| Live verification | Not tested |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #59 Lovable AI (summaries, questions, glossary, Ask AI)

| | |
|---|---|
| Area / original requirement | Integrations. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Needs Live Test / Complete / **Complete** |
| Development completed | Gemini/OpenAI features through the provider layer |
| Development state | Complete |
| Automated test evidence | AiServiceTest, OpenAiServiceTest, IntegrationProvidersTest |
| Live verification | Live PASS API (summary/quiz/glossary/ask/assistant via Gemini) |
| Acceptance | Live verified (on an earlier deployed build; re-verify after deploying this tree) |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Re-verify after deploy |
| External dependencies | - |

### #60 Google OAuth

| | |
|---|---|
| Area / original requirement | Integrations. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Needs Live Test / Blocked / **Blocked** |
| Development completed | Shared Google OAuth client managed in Admin > Integrations |
| Development state | Complete (decision/asset pending where noted) |
| Automated test evidence | IntegrationProvidersTest, IntegrationManagementTest |
| Live verification | Same as #4 |
| Acceptance | Blocked (external): not live verified |
| Remaining categories | D:needs live provider verification; E:needs client credentials or decision |
| Exact remaining work | As #4 |
| External dependencies | Google Cloud OAuth client |

### #61 Google Calendar API

| | |
|---|---|
| Area / original requirement | Integrations. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Needs Live Test / Blocked / **Blocked** |
| Development completed | Calendar API provider with health test on the shared client |
| Development state | Complete (decision/asset pending where noted) |
| Automated test evidence | IntegrationProvidersTest, GoogleCalendarSyncTest |
| Live verification | Not tested |
| Acceptance | Blocked (external): not live verified |
| Remaining categories | D:needs live provider verification; E:needs client credentials or decision |
| Exact remaining work | Live Calendar API run |
| External dependencies | Google consent + test account |

### #62 Google Drive

| | |
|---|---|
| Area / original requirement | Integrations. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Partial / Partial / **Partial** |
| Development completed | Drive connect, list, paging, search, disconnect and import-into-lecture (flag DRIVE_IMPORT_ENABLED, default OFF) with type/size/ownership checks |
| Development state | Complete (decision/asset pending where noted) |
| Automated test evidence | B5GoogleDriveTest, DriveImportTest (new, 5); e2e b5-google-flows (Drive x9) |
| Live verification | Not tested |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending; D:needs live provider verification; E:needs client credentials or decision |
| Exact remaining work | Client decision to enable import; live Drive run |
| External dependencies | Client decision; Google consent |

### #63 WhatsApp summaries

| | |
|---|---|
| Area / original requirement | Integrations. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Missing / Missing / **Partial** |
| Development completed | Complete WhatsApp module: admin approval/members/mapping/files/runs/audit, student summaries with anonymised transcripts, Bearer webhook auth, signed attachment links |
| Development state | Complete (decision/asset pending where noted) |
| Automated test evidence | WhatsAppIntegrationTest (24); e2e whatsapp-module |
| Live verification | N/A (no backend) |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending; D:needs live provider verification; E:needs client credentials or decision |
| Exact remaining work | Live with Green API: credentials, authorised group, webhook token; client decision on phone matching (CM-B9-07) |
| External dependencies | Green API instance + group; client decision |

### #64 Payments / checkout / webhooks

| | |
|---|---|
| Area / original requirement | Integrations. Workbook note: Excluded from current scope |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Excluded / Excluded / **Excluded** |
| Development completed | Out of scope: checkout answers 503 by design; the harness now forces payments OFF |
| Development state | Out of scope |
| Automated test evidence | PaymentSecurityTest; e2e checkout, lang-matrix (503 state) |
| Live verification | N/A |
| Acceptance | Out of scope |
| Remaining categories | - |
| Exact remaining work | Not in scope |
| External dependencies | - |

### #65 Email notifications

| | |
|---|---|
| Area / original requirement | Integrations. Workbook note: Auth emails only |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Needs Live Test / Blocked / **Blocked** |
| Development completed | WebXceed/SMTP providers, queued mail with retry and logging, notification emails |
| Development state | Complete (decision/asset pending where noted) |
| Automated test evidence | NotificationEmailTest, B7EmailRetryAndLoggingTest, B11SmtpMailTest, ReleaseAccountEmailTest |
| Live verification | Not tested |
| Acceptance | Blocked (external): not live verified |
| Remaining categories | D:needs live provider verification; E:needs client credentials or decision |
| Exact remaining work | Send/receive reset and notification mail on staging; SPF/DKIM; rotate the CRM key |
| External dependencies | SMTP/CRM credentials + mailbox |

### #66 Laravel API on api.talimi.co, nginx/Forge deploy

| | |
|---|---|
| Area / original requirement | Infrastructure. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Needs Live Test / Blocked / **Blocked** |
| Development completed | Release tooling and docs: security gate, CPA isolation, restore drill, manual release, deployment checklist (not executed) |
| Development state | Complete |
| Automated test evidence | B5InfraProductionDefaultsTest, B5InfraSecurityHeadersTest, B5InfraSeederSafetyTest, B5InfraMigrationRerunTest |
| Live verification | Partial (staging, mostly API-level) |
| Acceptance | Blocked (external): not live verified |
| Remaining categories | F:needs infrastructure approval |
| Exact remaining work | Production deploy, DNS/TLS, CPA isolation, security gate (currently NO-GO), owner approval |
| External dependencies | Infrastructure approval |

### #67 CORS for *.talimi.co + Lovable preview

| | |
|---|---|
| Area / original requirement | Infrastructure. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | CORS for talimi.co and preview hosts, preflight cache |
| Development state | Complete |
| Automated test evidence | CorsConfigTest, CorsPreflightCacheTest |
| Live verification | Partial (staging, mostly API-level) |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | Deploy |
| External dependencies | - |

### #68 Queue worker (timeout 1800)

| | |
|---|---|
| Area / original requirement | Infrastructure. Workbook note: (none) |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Needs Live Test / Needs Live Test / **Needs Live Test** |
| Development completed | Database queue, retries/backoff, stalled-lecture recovery command, queue health, lazy reminder delivery; the Scheduler stays disabled |
| Development state | Complete |
| Automated test evidence | LectureProcessingTest, LectureFailureRecoveryTest, PruneLectureUploadsTest, LazyReminderDeliveryTest, QueueAndRealtimeConfigTest |
| Live verification | Live PARTIAL (worker processed a job); scheduler disabled |
| Acceptance | Not live verified |
| Remaining categories | D:needs live provider verification; F:needs infrastructure approval |
| Exact remaining work | Owner approval to enable the Scheduler; live check of scheduled jobs and queue recovery |
| External dependencies | Owner approval |

### #69 Automated tests (PHP/frontend/E2E)

| | |
|---|---|
| Area / original requirement | Infrastructure. Workbook note: A few PHP tests only |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Complete / Complete / **Complete** |
| Development completed | Automated suites: backend 1229, frontend unit, Playwright 695-test suite with disposable DB and stubs |
| Development state | Complete |
| Automated test evidence | php artisan test; node e2e/run-all.mjs |
| Live verification | N/A (not a runtime feature) |
| Acceptance | Not live verified |
| Remaining categories | C:locally complete, deployment pending |
| Exact remaining work | - |
| External dependencies | - |

### #70 Student levels & perks

| | |
|---|---|
| Area / original requirement | Excluded / Later. Workbook note: Excluded from current scope |
| Baseline 2026-11-11 / previous 2026-11-26 / latest | Excluded / Excluded / **Excluded** |
| Development completed | Out of scope (student levels and perks, future phase) |
| Development state | Out of scope |
| Automated test evidence | - |
| Live verification | N/A |
| Acceptance | Out of scope |
| Remaining categories | - |
| Exact remaining work | Not in scope |
| External dependencies | - |

---

## Update 2026-11-27 (final, after the client decisions)

**Exact counts: 51 Complete (local) / 8 Partial / 7 Blocked / 2 Needs Live Test / 2 Out of scope = 70.** (Before: 47 / 12 / 7 / 2 / 2.)
Moved to Complete (local): #5, #10, #15, #34. Nothing is deployed or live verified. Machine-readable: `audit/remediation/feature-status-2026-11-27-decisions.csv`.

No independently achievable development or verification task remains: everything still open needs a client input, a real credential/consent, a deployment, or an owner approval (listed below). Verified locally: backend 1276/1276, Playwright 741/7/1 then all 7 fixed and re-run green, migrations fresh/upgrade/rollback.

### 17 incomplete features (in-scope, none Complete)

| # | Feature | Status | Remaining dependency |
|---|---|---|---|
| 9 | Summary page (HTML, RTL, per-block direction) | Partial | Deploy the local fixes (blank-body guard, nested math, tables, PDF footer) to staging; then 20 hard reloads, a table summary and a PDF download live. FRONTEND_URL must be set per environment (www.talimi.co / staging.talimi.co, confirmed). |
| 11 | Mobile-friendly summary layout | Partial | Client decision on tables (regenerate old summaries or leave them); live check at 375/390/768 px after deploy. |
| 32 | Booking & live sessions | Partial | Deploy local fixes (timezone label, future-session completion 422); live booking with QA mentor/student; MySQL concurrency check of the slot lock. |
| 33 | Reviews | Partial | Deploy the review-tags fix; live check of tag persistence, mentor Report, admin moderation, public mentor page. |
| 51 | Branding: logo, favicon, icons page | Partial | Built from the supplied PNGs. Still needed from the client: dark-background logo variant, higher-resolution icon art (the supplied icon is upscaled to 1024), og:image/social sharing image, final landing page; native Capacitor icons not regenerated; live check. |
| 52 | Multi-language EN / AR / HE | Partial | Native Arabic/Hebrew review (client is checking); deploy the translation fixes and live-check admin/mentor screens. |
| 62 | Google Drive | Partial | Drive import is on by default and passes against the Google stub. Needs the real consent of the account holder of the authorised test account (talimi.info@gmail.com) and a live import. |
| 63 | WhatsApp summaries | Partial | Phone verification + automatic matching built and tested without Green API. Needs Green API credentials, webhook token and an authorised test group (client sends later); the verification-code delivery is NEEDS LIVE TEST. |
| 7 | Audio/video upload + processing pipeline | Needs Live Test | Large video upload and failure cases on staging; ffmpeg on the worker host. |
| 68 | Queue worker (timeout 1800) | Needs Live Test | Owner approval to enable the Scheduler (stays OFF); live check of scheduled jobs and queue recovery. |
| 4 | Google OAuth sign-in | Blocked | Google OAuth client + consent test user (talimi.info@gmail.com authorised, consent by the account holder); staging failed on the CA bundle on 23 Nov. |
| 39 | Google Calendar 2-way sync | Blocked | Real Google consent + worker; live two-way sync with no duplicates. |
| 41 | Connect/disconnect in profile settings | Blocked | Real Google consent; live connect/disconnect/revoke from profile settings. |
| 60 | Google OAuth | Blocked | Same as #4. |
| 61 | Google Calendar API | Blocked | Real Google Calendar API run (consent + test account). |
| 65 | Email notifications | Blocked | SMTP credentials, mailbox access for talimi.info@gmail.com and SPF/DKIM/DMARC confirmation; runbook `docs/release/EMAIL-VERIFICATION-RUNBOOK.md`; rotate the CRM key. |
| 66 | Laravel API on api.talimi.co, nginx/Forge deploy | Blocked | Production deploy, DNS/TLS, CPA isolation and the security gate (currently NO-GO); owner approval. Staging API is live. |

Counts check: 8 Partial + 2 Needs Live Test + 7 Blocked = 17 incomplete; 51 Complete + 17 + 2 Out of scope = 70.

---

## Live acceptance on staging, 2026-11-30 (evidence-based; does not replace the development baselines above)

Backend `e3a071c` verified live. Original 70, live: **24 PASS / 27 PARTIAL / 0 FAIL / 14 BLOCKED / 3 NOT TESTED / 2 OUT OF SCOPE** (24 fully verified live; the earlier 51/8/7/2/2 stays the development view). Meeting 114, live: **38 PASS / 36 PARTIAL / 2 FAIL / 25 BLOCKED / 13 NOT TESTED**. Recorded live tests: 116 (97 PASS, 12 PARTIAL, 3 FAIL, 4 BLOCKED). Per-requirement evidence: `audit/remediation/live-acceptance-2026-11-27/master-matrix.csv` and `FINAL-LIVE-ACCEPTANCE-REPORT-2026-11-30.md`; trackers `audit/remediation/feature-status-2026-11-30-live.csv`, `meeting-114-live-2026-11-30.csv`. New live findings: LB-01 pricing text (open, data step), LB-02 Ask AI timeout/500 (fixed locally, awaiting deployment), LB-03 Drive disabled (resolved), LB-04 frontend built without Reverb variables (open, redeploy). Nothing in this section is production verification (#66 stays outside it).
