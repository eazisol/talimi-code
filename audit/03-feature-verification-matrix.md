# Feature verification matrix

**Project:** Talimi  
**Audit date:** 2026-09-23  
**Claimed source:** `Talimi_Project_Status.xlsx` sheet `Feature Status` (70 data rows)  
**Mode:** Audit only. Spreadsheet status is a claim, not proof.

Frontend Vite **does not boot** on this Windows machine (`@lovable.dev/mcp-js` path check). Runtime evidence is Laravel API (`audit/tools/api-probe.py`), PHPUnit, database seed, and static traces. UI-only behavior that could not be clicked is not marked VERIFIED COMPLETE.

## Status vocabulary

| Status | Meaning |
|---|---|
| VERIFIED COMPLETE | Required path exists and was proven for the claimed user outcome (API and/or tests). Frontend wiring exists where the feature needs a screen. |
| PARTIAL | Real implementation, but a gap, stale claim, missing live proof, or incomplete user outcome |
| MISSING | No backend (or no real data path) for the claimed outcome |
| NONFUNCTIONAL | Code exists but the claimed outcome fails at runtime |
| NOT TESTABLE | Implementation may exist; this environment could not prove it (no keys, no UI) |
| EXCLUDED FROM SCOPE | Payments; student levels & perks |

## Counts

| Verified status | Count |
|---|---|
| VERIFIED COMPLETE | 13 |
| PARTIAL | 43 |
| MISSING | 2 |
| NONFUNCTIONAL | 1 |
| NOT TESTABLE | 9 |
| EXCLUDED FROM SCOPE | 2 |
| **Total** | **70** |

### Claimed status vs verified status

| Claimed in sheet | Rows | Verified Complete | Partial | Missing | Nonfunctional | Not Testable | Excluded |
|---|---|---|---|---|---|---|---|
| Done | 48 | 9 | 29 | 0 | 1 | 9 | 0 |
| Partial | 6 | 0 | 6 | 0 | 0 | 0 | 0 |
| Not done | 16 | 4 | 8 | 2 | 0 | 0 | 2 |
| **All rows** | **70** | **13** | **43** | **2** | **1** | **9** | **2** |

39 of 48 rows claimed **Done** did not reach Verified Complete.

Phase 3 normalization (2026-09-23): the free-plan duration row was moved from VERIFIED COMPLETE to PARTIAL because enforcement is a **per-lecture maximum**, not a cumulative monthly minute cap. See record 15.

Machine-readable copy: `audit/03-feature-verification-matrix.csv`.

---

## Claimed Done that failed verification

These rows are **Done / 100%** in the sheet but are **not** VERIFIED COMPLETE:

Forgot/reset password (NONFUNCTIONAL); Google OAuth sign-in (NOT TESTABLE); profile delete semantics (PARTIAL); student verification E2E (PARTIAL); upload+AI pipeline live (PARTIAL / NOT TESTABLE); summary HTML/RTL/beautify/mobile layout (PARTIAL / NOT TESTABLE); Ask AI and question generation live (PARTIAL); books signed-download + IDOR (PARTIAL); flashcards contract (PARTIAL); glossary empty demo (PARTIAL); sharing only on summaries (PARTIAL); forum/messaging/sessions/reviews/earnings live happy path (PARTIAL); Google Calendar live (NOT TESTABLE); blog public site (PARTIAL); mobile nav / branding (NOT TESTABLE); assistant free-text live (PARTIAL); dashboard layout UI (PARTIAL); “Lovable AI” (PARTIAL); email (PARTIAL); production Forge deploy (NOT TESTABLE); queue worker timeout in prod (PARTIAL).

## Claimed Not Done that are implemented

| Feature | Sheet | Verified |
|---|---|---|
| New course/folder in Summaries filter | Not done / 0% / cache | PARTIAL — `useStudentDataRefresh` reloads courses/folders |
| Free plan 120-minute monthly cap | Not done / no server enforcement | **PARTIAL** — per-lecture 120-minute max exists; **no monthly minute total** |
| Video → MP3 client conversion (65MB) | Not done / ffmpeg.wasm not added | PARTIAL — `src/lib/video-to-audio.ts` + `@ffmpeg/*` |
| Warn on logout / tab close during upload | Not done | PARTIAL — `beforeunload` + logout confirm |
| Book drag & drop | Not done | PARTIAL — `books.tsx` drop zone |
| New book appears immediately | Not done / missing refetch | PARTIAL — `useStudentDataRefresh(['books'])` |
| Mentor/provider onboarding backend | Not done / UI only | PARTIAL — register role mentor + `POST /mentor/profile/certificate` + admin review |
| Provider plan entitlement gating | Not done / stub | **VERIFIED COMPLETE** — `ProviderAccess` + 15 tests + live 403 |
| Issue reporting | Not done / no endpoint | PARTIAL — `POST /support/reports` + admin panel + 3 tests |
| Weekly goal / streak / recent summaries & courses | Not done | **VERIFIED COMPLETE** — `DashboardController` + `DashboardProgressTest` + live dashboard JSON |

Still correctly missing or excluded: books “Other” language; WhatsApp; payments; student levels.

---

# Records

Each record: Area, Feature, Claimed status, Claimed %, Claimed notes, Verified status, Verification method, Frontend, API/backend, Database, Authz, Automated tests, Runtime/manual, Problems, Recommended action, Priority.

---

### 1. Auth & Accounts — Register / login / logout

- **Claimed:** Done / 1.0 / Laravel Sanctum + frontend flows
- **Verified:** VERIFIED COMPLETE
- **Method:** API probe + source
- **Frontend:** `/login`, `/signup`, `AuthProvider` (UI not booted)
- **API:** `POST /auth/register` 201 (new user), duplicate 422; login 200 + token; invalid 401 `INVALID_CREDENTIALS`; `GET /auth/me` 200; logout 200; me after logout 401
- **DB:** `users`, `personal_access_tokens`
- **Authz:** Public auth routes; me/logout sanctum
- **Tests:** Covered indirectly in many Feature tests via `actingAs`
- **Runtime:** Seeded `demo@talimi.app` / `password`
- **Problems:** UI not clicked; register role mentor allowed
- **Action:** None for API path
- **Priority:** N/A

### 2. Auth & Accounts — Onboarding flow

- **Claimed:** Done / 1.0
- **Verified:** PARTIAL
- **Method:** Source + route
- **Frontend:** `signup.tsx` posts `/auth/onboarding` (college/major/year/locale)
- **API:** `POST /auth/onboarding` + `OnboardingRequest`; Google returns `needs_onboarding`
- **DB:** user profile columns
- **Authz:** Authenticated
- **Tests:** `GoogleSignupTest` asserts `needs_onboarding`
- **Runtime:** Not exercised as a full signup wizard
- **Problems:** No live wizard run
- **Action:** Run one student + one mentor signup on a booting UI
- **Priority:** P2

### 3. Auth & Accounts — Forgot / reset password

- **Claimed:** Done / 1.0
- **Verified:** NONFUNCTIONAL
- **Method:** Live POST + source
- **Frontend:** `/forgot-password`, `/reset-password`
- **API:** `POST /auth/forgot-password` **500** `Route [password.reset] not defined`. `POST /auth/reset-password` exists
- **DB:** `password_reset_tokens` table exists
- **Authz:** Public
- **Tests:** None found that send a reset link
- **Runtime:** Failed
- **Problems:** Laravel `ResetPassword` notification requires a named web route that does not exist. Two mail stacks (`AUD-P1-001`, `AUD-P2-030`)
- **Action:** Custom notification using `FRONTEND_URL`
- **Priority:** P1 (`AUD-P1-001`)

### 4. Auth & Accounts — Google OAuth sign-in

- **Claimed:** Done / 1.0 / Socialite
- **Verified:** NOT TESTABLE
- **Method:** Static + `GoogleSignupTest` fakes
- **Frontend:** `google-api.ts` popup / Capacitor Browser; `/auth/callback`
- **API:** `GoogleAuthController` state-in-cache, incremental scopes
- **DB:** `google_id`, encrypted tokens, scopes
- **Authz:** State 10 min; tokens never sent to the browser
- **Tests:** `GoogleSignupTest`
- **Runtime:** No client id/secret
- **Problems:** Cannot disprove; cannot prove
- **Action:** Staging smoke
- **Priority:** N/A (audit limitation; not a product defect)

### 5. Auth & Accounts — Profile edit, password change, avatar, delete account

- **Claimed:** Done / 1.0
- **Verified:** PARTIAL
- **Method:** Source
- **Frontend:** `/profile`, `/profile/edit`, `/profile/settings`
- **API:** `ProfileController` update / password / avatar stream / destroy
- **DB:** `users.avatar_path`, hashed password
- **Authz:** Self only; password change revokes other tokens
- **Tests:** Not specifically re-run
- **Runtime:** Not fully probed
- **Problems:** Destroy **suspends** and leaves data (`AUD-P2-024`)
- **Action:** Implement real delete or rename
- **Priority:** P2 (`AUD-P2-024`)

### 6. Auth & Accounts — Student verification (proof + admin review)

- **Claimed:** Done / 1.0 / Pricing $25 / $20 verified
- **Verified:** PARTIAL
- **Method:** API + source
- **Frontend:** profile settings + admin queue
- **API:** `GET/POST /student/verification`; admin approve/reject/proof. Probe GET 200 `data: null`
- **DB:** `student_verifications`
- **Authz:** Owner + admin
- **Tests:** Not a dedicated file; admin helpers exist
- **Runtime:** No file upload in probe
- **Problems:** Pricing copy not verified against plans; upload not live
- **Action:** Upload one proof and approve
- **Priority:** P2

### 7. Recordings & Summaries — Audio/video upload + processing pipeline

- **Claimed:** Done / 1.0 / Queue worker
- **Verified:** PARTIAL
- **Method:** Source + tests (no live AI)
- **Frontend:** `/record`, `upload-manager.ts` simple + chunked
- **API:** `POST /lectures`, `/lectures/uploads/*`, `ProcessLectureJob`
- **DB:** `lectures`, private audio
- **Authz:** Owner + quota
- **Tests:** `ChunkedLectureUploadTest`, `LectureProcessingTest`, retry/archive tests
- **Runtime:** Worker process starts; no audio job completed with AI
- **Problems:** Live pipeline NOT TESTABLE; worker timeout must be 1800 (AUD-P1-007)
- **Action:** Staging lecture with a test key
- **Priority:** P1

### 8. Recordings & Summaries — AI summary generation

- **Claimed:** Done / 1.0
- **Verified:** NOT TESTABLE
- **Method:** Static + mocked tests
- **Frontend:** Summary appears after lecture `ready`
- **API:** `AiService` / Gemini default
- **DB:** `summaries.content_markdown` + `content_html`
- **Authz:** Owner
- **Tests:** `SummaryRichTextTest` pipeline mock (HTML now written; test stale)
- **Runtime:** No API key
- **Problems:** Claimed Done cannot be live-proven
- **Action:** Staging
- **Priority:** P1

### 9. Recordings & Summaries — Summary page (HTML, RTL, per-block direction)

- **Claimed:** Done / 1.0
- **Verified:** PARTIAL
- **Method:** Source
- **Frontend:** `summaries.$id.tsx` `applyLanguageDirection`, `dir`, RTL heuristic
- **API:** `content_html` purified
- **DB:** `summaries.content_html`
- **Authz:** Owner on private show
- **Tests:** Rich-text feature tests
- **Runtime:** UI not booted
- **Problems:** Frontend `innerHTML` sink; Purifier allows `div`/`span`. XSS was **not** demonstrated (`AUD-P2-029`)
- **Action:** Browser pass on AR/HE summary; keep purify-on-set
- **Priority:** P2 (`AUD-P2-029`)

### 10. Recordings & Summaries — Beautify / clean markdown

- **Claimed:** Done / 1.0
- **Verified:** PARTIAL
- **Method:** Source
- **Frontend:** `beautifyHtml()` in `summaries.$id.tsx`
- **API:** Optional HTML update
- **DB:** Persisted on save
- **Authz:** Owner update
- **Tests:** None targeting beautify
- **Runtime:** UI not booted
- **Problems:** Client-only cleanup
- **Action:** UI click
- **Priority:** P3

### 11. Recordings & Summaries — Mobile-friendly summary layout

- **Claimed:** Done / 1.0 / Tables/images constrained
- **Verified:** NOT TESTABLE
- **Method:** Source only
- **Frontend:** CSS/classes on editor; `contentEditable` off in native app
- **API:** n/a
- **DB:** n/a
- **Authz:** n/a
- **Tests:** None
- **Runtime:** No browser
- **Problems:** Cannot verify tables/images
- **Action:** Mobile viewport pass
- **Priority:** P3

### 12. Recordings & Summaries — Ask AI on summary

- **Claimed:** Done / 1.0
- **Verified:** PARTIAL
- **Method:** Source + throttle
- **Frontend:** Ask panel on summary page
- **API:** `POST /ask` ownership when `summary_id` set; history endpoint
- **DB:** `summary_ai_questions`
- **Authz:** Owner if summary provided
- **Tests:** `SummaryAiHistoryTest`
- **Runtime:** No live model
- **Problems:** `summary_id` nullable — general AI + cost, not IDOR (`AUD-P2-026`)
- **Action:** Require owned source if product policy demands it; add a spend budget
- **Priority:** P2 (`AUD-P2-026`)

### 13. Recordings & Summaries — Question generation from summary

- **Claimed:** Done / 1.0 / Includes 429 backoff
- **Verified:** PARTIAL
- **Method:** `QuizGenerationTest` (Http fake)
- **Frontend:** Study tools create quiz
- **API:** `POST /quizzes` throttle 10/min; 429/502 mapped
- **DB:** `quizzes`, `quiz_questions`
- **Authz:** Owned summary/folder
- **Tests:** Passed in suite (not in the 24 failures)
- **Runtime:** Live model not called
- **Problems:** 429 is provider-level fallback, not a user-visible backoff UI proof
- **Action:** Keep tests; staging live call
- **Priority:** P2

### 14. Recordings & Summaries — New course/folder appears in Summaries filter

- **Claimed:** Not done / 0.0 / Cache not invalidated
- **Verified:** PARTIAL
- **Method:** Source
- **Frontend:** `summaries.index.tsx` `useStudentDataRefresh(['courses','folders','summaries','books'])` refetches lists. Dummy INITIAL constant unused
- **API:** `GET /courses`, `/folders`, `/summaries`
- **DB:** n/a
- **Authz:** Owner lists
- **Tests:** None for cache
- **Runtime:** UI not booted — refresh not clicked
- **Problems:** Sheet is stale; UI proof missing
- **Action:** Create course on a running UI and confirm filter
- **Priority:** P3

### 15. Recordings & Summaries — Free plan 120-minute monthly cap

- **Claimed:** Not done / 0.0 / No server-side enforcement
- **Verified:** PARTIAL
- **Method:** PHPUnit + `LectureIntake` + `User::getCurrentUsage` + `PlanSeeder`
- **Frontend:** Quota/usage from `/auth/me` (upload *count*, not minutes)
- **API:** `LectureIntake::assertDurationAllowed` rejects a single lecture longer than 120 minutes (`422 LECTURE_TOO_LONG`). `User::canUpload` / `uploads_per_month` limits how many files may be uploaded in a calendar month (free plan: 3). There is **no** sum of `duration_seconds` across the month.
- **DB:** `plans.features.max_lecture_minutes` (per lecture); `usage_counters.uploads_used` (monthly file count)
- **Authz:** Plan-based
- **Tests:** `LectureDurationCapTest` 6 passed (per-lecture length only)
- **Runtime:** Tests only
- **Problems:** The requirement is a **120-minute monthly cap**. The implementation is a **120-minute per-lecture maximum** plus a separate **3 uploads/month** counter. A free user can upload three 119-minute lectures (~357 minutes) in one month. Unknown duration is allowed through (`AUD-P2-015`).
- **Action:** If the product rule is monthly minutes, persist and sum `duration_seconds` (or probed duration) per billing period and reject when the remaining allowance is insufficient. If the product rule is per-lecture length, update the status sheet. Reject or probe unknown duration on the free plan.
- **Priority:** P2

### 16. Recordings & Summaries — Video to MP3 client conversion (65MB)

- **Claimed:** Not done / 0.0 / ffmpeg.wasm not added
- **Verified:** PARTIAL
- **Method:** Source + package.json
- **Frontend:** `video-to-audio.ts`, `@ffmpeg/ffmpeg` 0.12.15, 65MB cap, jsDelivr core
- **API:** Receives MP3 as a normal lecture
- **DB:** n/a
- **Authz:** n/a
- **Tests:** None
- **Runtime:** Not executed
- **Problems:** Sheet stale; CDN dependency (AUD-P2-014)
- **Action:** Convert one video on a booting browser
- **Priority:** P2

### 17. Recordings & Summaries — Warn on logout / tab close during upload

- **Claimed:** Not done / 0.0
- **Verified:** PARTIAL
- **Method:** Source
- **Frontend:** `upload-manager` `beforeunload`; `AppShell.requestSignOut` confirm
- **API:** n/a
- **DB:** n/a
- **Authz:** n/a
- **Tests:** None
- **Runtime:** UI not booted
- **Problems:** Sheet stale
- **Action:** UI click during an upload
- **Priority:** P3

### 18. Courses & Books — Dedicated Courses page (CRUD, colors, links)

- **Claimed:** Done / 1.0
- **Verified:** VERIFIED COMPLETE
- **Method:** API probe
- **Frontend:** `/courses` + refresh helper
- **API:** create 201, get 200, put 200, delete 200 on `Audit Course`
- **DB:** `courses`
- **Authz:** IDOR get as other user → 404
- **Tests:** Indirect
- **Runtime:** CRUD succeeded
- **Problems:** Color null on create then defaulted
- **Action:** None
- **Priority:** N/A

### 19. Courses & Books — Book upload (title + PDF/EPUB), signed download

- **Claimed:** Done / 1.0
- **Verified:** PARTIAL
- **Method:** Source + `Phase1ApiGapsTest` EPUB/PDF create + share tests nearby
- **Frontend:** `/books`
- **API:** `POST /books`; `download` returns temporary signed URL (`books.file`, 30 min)
- **DB:** `books` private disk
- **Authz:** Index/show scoped; signed file streams by id (signature is the gate). `course_id` global exists (AUD-P1-002)
- **Tests:** Create PDF/EPUB assertions exist
- **Runtime:** Probe `GET /books` 200 empty for demo
- **Problems:** Signed download not HTTP-probed; course_id IDOR
- **Action:** Fix course_id rule; probe download
- **Priority:** P1

### 20. Courses & Books — Book drag & drop upload

- **Claimed:** Not done / 0.0
- **Verified:** PARTIAL
- **Method:** Source
- **Frontend:** `books.tsx` `onDragOver` / `onDrop` → `pickFile`
- **API:** Same store
- **DB:** Same
- **Authz:** Same
- **Tests:** None
- **Runtime:** UI not booted
- **Problems:** Sheet stale
- **Action:** UI drop
- **Priority:** P3

### 21. Courses & Books — 'Other' language free-text on books

- **Claimed:** Not done / 0.0
- **Verified:** MISSING
- **Method:** Source
- **Frontend:** `books.tsx` has title/author/file only — **no language field**. Record page has Other language for **lectures**
- **API:** `StoreBookRequest` has no language
- **DB:** `books` has no language column
- **Authz:** n/a
- **Tests:** n/a
- **Runtime:** n/a
- **Problems:** Claim remains true
- **Action:** Add field or drop the requirement
- **Priority:** P3

### 22. Courses & Books — New book appears in My Books immediately

- **Claimed:** Not done / 0.0 / Missing refetch
- **Verified:** PARTIAL
- **Method:** Source
- **Frontend:** `useStudentDataRefresh(['books'], loadBooks)` + announce after mutations
- **API:** Index after create would include the row
- **DB:** n/a
- **Authz:** n/a
- **Tests:** None
- **Runtime:** UI not booted
- **Problems:** Sheet stale
- **Action:** UI upload
- **Priority:** P3

### 23. Study Tools — Flashcards CRUD + folder/book indexing

- **Claimed:** Done / 1.0
- **Verified:** PARTIAL
- **Method:** API list + source + failing PUT test
- **Frontend:** `/study` `StudyLive.tsx`
- **API:** decks/cards CRUD. Probe decks 200 (2 seeded decks, 18 due cards)
- **DB:** `flashcard_decks`, `flashcards`
- **Authz:** Other user deck 404
- **Tests:** `Phase1ApiGapsTest` PUT validation **fails** (stale 422)
- **Runtime:** List/due/stats 200
- **Problems:** Folder/book indexing not separately proven; PUT contract drift
- **Action:** Update test; verify generate-from-book
- **Priority:** P3

### 24. Study Tools — Spaced repetition (SRS)

- **Claimed:** Done / 1.0
- **Verified:** VERIFIED COMPLETE
- **Method:** API
- **Frontend:** Review UI
- **API:** `GET /study/due` 200 (18 cards); `/study/stats` totals/due/learning/mastered
- **DB:** `repetitions`, `interval_days`, `ease_factor`, `due_at`
- **Authz:** Owner decks
- **Tests:** Study paths in feature tests
- **Runtime:** Seeded cards all due
- **Problems:** Review POST not probed this phase
- **Action:** Optional: submit one review
- **Priority:** N/A

### 25. Study Tools — Glossary CRUD + AI generation

- **Claimed:** Done / 1.0
- **Verified:** PARTIAL
- **Method:** API + source
- **Frontend:** Study glossary tab
- **API:** CRUD + `POST /glossary/generate` throttle 10
- **DB:** `glossary_terms` — probe list empty for demo
- **Authz:** `user_id` scope
- **Tests:** Not re-run as a named filter
- **Runtime:** Empty list only
- **Problems:** AI generate not live
- **Action:** CRUD one term; staging generate
- **Priority:** P2

### 26. Study Tools — Public sharing tokens

- **Claimed:** Done / 1.0
- **Verified:** PARTIAL
- **Method:** Tests + frontend share buttons
- **Frontend:** `shareSummary` copies `share_url`
- **API:** `POST /summaries/{id}/share`; `GET /public/summaries/{id}?token=`
- **DB:** `summary_shares`
- **Authz:** Public token; test asserts no PII
- **Tests:** `test_share_persists_a_token_and_public_summary_uses_it_without_pii`
- **Runtime:** Not HTTP-probed this phase
- **Problems:** Decks/glossary have **no** share tokens (AUD-P3-008)
- **Action:** Clarify scope
- **Priority:** P3

### 27. Community — Forum threads, replies, reactions

- **Claimed:** Done / 1.0
- **Verified:** PARTIAL
- **Method:** API list + source + Forum tests
- **Frontend:** `/community` `Forum.tsx`
- **API:** threads/replies/reactions. Probe list 200 empty
- **DB:** `forum_threads`, `forum_replies`, `forum_reactions`
- **Authz:** Author/admin delete
- **Tests:** `ForumModerationTest` 7 passed
- **Runtime:** No thread created in probe
- **Problems:** Empty seed; UI not used
- **Action:** Create thread via API in a later pass
- **Priority:** P2

### 28. Community — Reporting + admin moderation queue

- **Claimed:** Partial / 0.7 / End-to-end unverified
- **Verified:** PARTIAL
- **Method:** Tests + admin probe + dual UI
- **Frontend:** Forum uses `forumApi.report`. Group pages use **in-memory** `addReport`
- **API:** `POST /forum/reports`; admin list/update. Probe admin reports 200 `[]`
- **DB:** `forum_reports`
- **Authz:** Admin on queue
- **Tests:** `ForumModerationTest` passed
- **Runtime:** Empty queue; no new report posted
- **Problems:** Two report systems (AUD-P2-006). Sheet 70% is still fair
- **Action:** Remove fake group reports; post one real report
- **Priority:** P2

### 29. Community — Mentor badge on forum posts

- **Claimed:** Done / 1.0
- **Verified:** PARTIAL
- **Method:** Source
- **Frontend:** `MentorBadge` if `role === "mentor"` — label hardcoded `"Mentor"`
- **API:** `ForumThreadResource.author.role`
- **DB:** `users.role`
- **Authz:** n/a
- **Tests:** None
- **Runtime:** No threads
- **Problems:** i18n gap (AUD-P2-016)
- **Action:** Translate badge
- **Priority:** P3

### 30. Mentors & Sessions — Mentor profiles & availability

- **Claimed:** Done / 1.0
- **Verified:** PARTIAL
- **Method:** API
- **Frontend:** `/mentors`, `/mentor/profile`, availability editor
- **API:** Public list empty. Mentor `GET /mentor/profile` 200. Availability PUT/GET **403** `PROVIDER_PLAN_INACTIVE`
- **DB:** `mentor_profiles`, `mentor_availabilities` seeded
- **Authz:** `ProviderAccess`
- **Tests:** `ProviderEntitlementTest`
- **Runtime:** Confirmed 403 + empty marketplace
- **Problems:** Seed vs flag (AUD-P1-008)
- **Action:** Activate demo plan or change seeder
- **Priority:** P1

### 31. Mentors & Sessions — Timezone-aware slots + exceptions

- **Claimed:** Done / 1.0 / Asia/Jerusalem default
- **Verified:** PARTIAL
- **Method:** Source + `CalendarTimeZoneTest`
- **Frontend:** `AvailabilityEditor`
- **API:** weekday slots + exceptions
- **DB:** `mentor_availability_exceptions`
- **Authz:** Provider-active
- **Tests:** Timezone tests exist
- **Runtime:** Availability API blocked by plan
- **Problems:** Cannot book a slot live
- **Action:** Enable plan then book across DST
- **Priority:** P2

### 32. Mentors & Sessions — Booking & live sessions

- **Claimed:** Done / 1.0
- **Verified:** PARTIAL
- **Method:** Source + empty list
- **Frontend:** `/sessions`, `/mentors/$id`
- **API:** session CRUD/status. Probe `GET /sessions` 200 `[]`
- **DB:** `mentor_sessions`
- **Authz:** Participants + provider gate
- **Tests:** Booking types appear in notification tests
- **Runtime:** No booking created
- **Problems:** Marketplace empty blocks the happy path
- **Action:** Activate mentor; book one session
- **Priority:** P1

### 33. Mentors & Sessions — Reviews

- **Claimed:** Done / 1.0
- **Verified:** PARTIAL
- **Method:** Source
- **Frontend:** `/review/$id`, admin reviews
- **API:** `SessionReviewController`; admin list
- **DB:** `session_reviews`
- **Authz:** Student of session / admin
- **Tests:** Not isolated this phase
- **Runtime:** None
- **Problems:** Depends on completed sessions
- **Action:** Complete a session and review
- **Priority:** P2

### 34. Mentors & Sessions — Real-time messaging (long polling)

- **Claimed:** Done / 1.0 / Read receipts, auto-scroll
- **Verified:** PARTIAL
- **Method:** Source + empty list
- **Frontend:** `/messages` `LiveMessages.tsx`
- **API:** conversations + `poll` (~20s). Probe list 200 `[]`
- **DB:** `conversations`, `conversation_messages.read_at`
- **Authz:** Participants; store allows any `user_id` (AUD-P2-012)
- **Tests:** Notification type `message.received`
- **Runtime:** Reverb process up; no message sent
- **Problems:** Open DM; UI not verified
- **Action:** Restrict counterparts; send one message
- **Priority:** P2

### 35. Mentors & Sessions — Mentor earnings screens

- **Claimed:** Done / 1.0 / Live API, payouts pending payments
- **Verified:** PARTIAL
- **Method:** API
- **Frontend:** `/mentor/earnings`
- **API:** 403 `PROVIDER_PLAN_INACTIVE` for seeded mentor
- **DB:** sessions + 15% fee in controller
- **Authz:** Provider-active
- **Tests:** Entitlement tests
- **Runtime:** Gated
- **Problems:** Payouts correctly out of scope
- **Action:** Activate plan and load summary
- **Priority:** P2

### 36. Mentors & Sessions — Mentor/provider onboarding submission

- **Claimed:** Not done / 0.0 / UI only, no backend
- **Verified:** PARTIAL
- **Method:** Source
- **Frontend:** `signup.tsx` provider steps + certificate upload + **disabled payout** placeholder
- **API:** register `role=mentor`; `POST /mentor/profile/certificate`; rejected profile resubmits to pending
- **DB:** `certificate_path`, `verification_status`
- **Authz:** Mentor role
- **Tests:** Entitlement / admin mentor
- **Runtime:** Not a full signup
- **Problems:** Sheet “no backend” is **false**. Payout step is fake (AUD-P2-020)
- **Action:** Update sheet; run one provider signup
- **Priority:** P2

### 37. Mentors & Sessions — Provider plan entitlement gating

- **Claimed:** Not done / 0.0 / Stub only
- **Verified:** VERIFIED COMPLETE
- **Method:** Tests + live 403
- **Frontend:** `AppShell` locks gated mentor routes when `provider.active` is false
- **API:** `ProviderAccess::assertActive`
- **DB:** `users.provider_plan_active`
- **Authz:** Admin always passes
- **Tests:** `ProviderEntitlementTest` 15 passed
- **Runtime:** Availability/earnings/students 403
- **Problems:** Sheet stale
- **Action:** Update sheet
- **Priority:** N/A

### 38. Calendar — Calendar page + weeks (Sun–Sat)

- **Claimed:** Done / 1.0
- **Verified:** PARTIAL
- **Method:** Source
- **Frontend:** `calendar.tsx` uses `calendarApi.items` (not `calendar-data.ts`)
- **API:** items window in Asia/Jerusalem
- **DB:** `calendar_events`, sessions
- **Authz:** Owner
- **Tests:** `CalendarEventTest`
- **Runtime:** Status 200 disconnected; items not listed in probe
- **Problems:** UI week grid not screenshot
- **Action:** Open calendar UI
- **Priority:** P3

### 39. Calendar — Google Calendar 2-way sync

- **Claimed:** Done / 1.0 / Polling + background sync
- **Verified:** NOT TESTABLE
- **Method:** Source + fake tests
- **Frontend:** connect/sync buttons
- **API:** `calendar:sync` every 15 min; `SyncGoogleCalendarJob`
- **DB:** links + busy blocks
- **Authz:** OAuth scopes
- **Tests:** `GoogleCalendarSyncTest`, `CalendarTwoWaySyncTest`, failure test
- **Runtime:** `connected: false`
- **Problems:** No Google account
- **Action:** Staging connect
- **Priority:** P2

### 40. Calendar — Timezone correctness (Asia/Jerusalem)

- **Claimed:** Done / 1.0 / Fixed 3h shift
- **Verified:** PARTIAL
- **Method:** `CalendarTimeZoneTest` + controller comments
- **Frontend:** `src/lib/timezone.ts` `APP_TIME_ZONE`
- **API:** Day bounds in Jerusalem
- **DB:** UTC storage assumed
- **Authz:** n/a
- **Tests:** Feature timezone tests
- **Runtime:** Not visually confirmed
- **Problems:** Live DST not observed
- **Action:** Keep tests as evidence
- **Priority:** P3

### 41. Calendar — Connect/disconnect in profile settings

- **Claimed:** Done / 1.0
- **Verified:** PARTIAL
- **Method:** Source + status API
- **Frontend:** `profile.settings.tsx` + drive/calendar pages
- **API:** status connected false; `GoogleService::revoke` is feature-scoped
- **DB:** scopes/tokens
- **Authz:** Self
- **Tests:** Disconnect logic in unit/feature calendar tests
- **Runtime:** Status only
- **Problems:** Live revoke not called
- **Action:** Staging
- **Priority:** P2

### 42. Admin — Admin dashboard on live data

- **Claimed:** Done / 1.0
- **Verified:** VERIFIED COMPLETE
- **Method:** API probe as admin
- **Frontend:** `/admin`
- **API:** `GET /admin/stats` 200 — users_total 3, mentors_active 1, summaries_total 2, growth series
- **DB:** Aggregates
- **Authz:** Student 403
- **Tests:** Indirect
- **Runtime:** Live numbers match seed
- **Problems:** `mentors_active` counts approved profiles, not `provider_plan_active`
- **Action:** Align KPI with marketplace visibility
- **Priority:** P3

### 43. Admin — Student verification queue

- **Claimed:** Done / 1.0
- **Verified:** VERIFIED COMPLETE
- **Method:** API
- **Frontend:** admin list
- **API:** `GET /admin/student-verifications` 200 empty + counts
- **DB:** table exists
- **Authz:** Admin
- **Tests:** Controller authorize
- **Runtime:** Endpoint works
- **Problems:** No pending row to approve
- **Action:** None for endpoint
- **Priority:** N/A

### 44. Admin — Student directory

- **Claimed:** Done / 1.0
- **Verified:** VERIFIED COMPLETE
- **Method:** API
- **Frontend:** `/admin/users`, `/admin/list`
- **API:** `GET /admin/users?role=student` 403 as student; 200 as admin
- **DB:** users paginated
- **Authz:** Admin
- **Tests:** `AdminUsageResetTest` listing
- **Runtime:** OK
- **Problems:** None
- **Action:** None
- **Priority:** N/A

### 45. Admin — Blog / marketing content

- **Claimed:** Done / 1.0
- **Verified:** PARTIAL
- **Method:** Admin list
- **Frontend:** `/admin/blog`, public `/blog`
- **API:** `GET /admin/blog` 200 `[]`
- **DB:** `blog_posts`
- **Authz:** Admin writes
- **Tests:** Not re-run
- **Runtime:** Empty
- **Problems:** Public blog not probed; no seeded posts
- **Action:** Create one post
- **Priority:** P3

### 46. Admin — Provider application review

- **Claimed:** Partial / 0.5 / Depends on onboarding backend
- **Verified:** PARTIAL
- **Method:** API
- **Frontend:** `/admin/mentors` + certificate link
- **API:** `GET /admin/mentors` 200 includes Dr. Layla (approved). approve/reject exist
- **DB:** verification_status
- **Authz:** Admin
- **Tests:** Entitlement / notification types
- **Runtime:** List works
- **Problems:** Onboarding backend **does** exist (sheet 50% is stale). Plan flag is a second step
- **Action:** Update sheet; test reject/resubmit
- **Priority:** P2

### 47. App Shell & UX — Mobile app-like navigation & safe areas

- **Claimed:** Done / 1.0
- **Verified:** NOT TESTABLE
- **Method:** Source
- **Frontend:** `MobileTabBar`, `MobileAppControls`, `?talimi_app=1`
- **API:** n/a
- **DB:** n/a
- **Authz:** n/a
- **Tests:** None
- **Runtime:** No device / no UI
- **Problems:** Capacitor loads beta
- **Action:** Device pass
- **Priority:** P2

### 48. App Shell & UX — Assistant Bot (option tree)

- **Claimed:** Done / 1.0
- **Verified:** VERIFIED COMPLETE
- **Method:** API
- **Frontend:** `AssistantBot.tsx` + fallback trees
- **API:** `GET /chatbot/options` 200 role student, greeting, options
- **DB:** `ChatbotOptionSeeder`
- **Authz:** Authenticated
- **Tests:** `ChatbotOptionsTest`
- **Runtime:** 200
- **Problems:** Includes WhatsApp option pointing at a missing feature
- **Action:** Hide WhatsApp node
- **Priority:** P3

### 49. App Shell & UX — Assistant free-text chat

- **Claimed:** Done / 1.0
- **Verified:** PARTIAL
- **Method:** Source
- **Frontend:** chat input
- **API:** `POST /assistant/chat` throttle 10; conversations CRUD
- **DB:** `assistant_conversations`
- **Authz:** Owner
- **Tests:** `AssistantConversationTest`
- **Runtime:** Live model not called
- **Problems:** NOT TESTABLE live
- **Action:** Staging
- **Priority:** P2

### 50. App Shell & UX — Issue reporting

- **Claimed:** Not done / 0.0 / No `/support/reports`
- **Verified:** PARTIAL
- **Method:** Tests + admin probe + source
- **Frontend:** support UI + `SupportReportsPanel`
- **API:** `POST /support/reports` exists. Admin list 200 empty
- **DB:** `support_reports`
- **Authz:** Auth user; admin update
- **Tests:** `SupportReportTest` 3 passed
- **Runtime:** Endpoint exists; student POST not in probe
- **Problems:** Sheet stale
- **Action:** Update sheet; submit one report
- **Priority:** P3

### 51. App Shell & UX — Branding: logo, favicon, icons page

- **Claimed:** Done / 1.0
- **Verified:** NOT TESTABLE
- **Method:** Source (`favicon.png`, `Logo`)
- **Frontend:** `__root.tsx` favicon; brand components
- **API:** n/a
- **DB:** n/a
- **Authz:** n/a
- **Tests:** None
- **Runtime:** UI down
- **Problems:** Cannot see icons
- **Action:** Visual pass
- **Priority:** P3

### 52. App Shell & UX — Multi-language EN / AR / HE

- **Claimed:** Partial / 0.85 / New strings added per feature
- **Verified:** PARTIAL
- **Method:** Source
- **Frontend:** typed dictionaries; `LocaleSync`
- **API:** `locale` on user/profile
- **DB:** `users.locale`
- **Authz:** n/a
- **Tests:** Email RTL test (env-dependent)
- **Runtime:** UI down
- **Problems:** Hardcoded English leftovers (AUD-P2-016). 85% claim is plausible
- **Action:** Grep remaining English UI
- **Priority:** P2

### 53. App Shell & UX — Language selector polish

- **Claimed:** Partial / 0.5
- **Verified:** PARTIAL
- **Method:** Source
- **Frontend:** `LanguageSwitcher` persists via `PUT /profile`. Hidden on `sm` breakpoint in app shell
- **API:** locale update
- **DB:** locale
- **Authz:** Self
- **Tests:** None
- **Runtime:** Not clicked
- **Problems:** Mobile hidden (AUD-P2-005). 50% still fair
- **Action:** Show on mobile
- **Priority:** P2

### 54. App Shell & UX — Global search

- **Claimed:** Done / 1.0
- **Verified:** VERIFIED COMPLETE
- **Method:** API
- **Frontend:** `GlobalSearch`
- **API:** `GET /search?q=variable` 200 — seeded summary hit
- **DB:** multi-table
- **Authz:** Owner-scoped
- **Tests:** `SearchTest`
- **Runtime:** 200
- **Problems:** Unbounded-ish per type but capped in controller
- **Action:** None
- **Priority:** N/A

### 55. Dashboard — Layout & cards

- **Claimed:** Done / 1.0
- **Verified:** PARTIAL
- **Method:** Source + API data
- **Frontend:** `dashboard.tsx` cards
- **API:** dashboard JSON complete
- **DB:** n/a
- **Authz:** Sanctum
- **Tests:** n/a
- **Runtime:** UI down
- **Problems:** Layout not seen
- **Action:** Browser
- **Priority:** P3

### 56. Dashboard — Weekly goal (real data)

- **Claimed:** Not done / 0.0
- **Verified:** VERIFIED COMPLETE
- **Method:** Tests + controller + frontend wiring
- **Frontend:** `WeeklyGoalDialog` writes API then local state
- **API:** `weekly_goal` object on dashboard
- **DB:** `weekly_goals`
- **Authz:** Owner
- **Tests:** `DashboardProgressTest` 4 passed
- **Runtime:** Dashboard JSON includes the fields (demo may be null until set)
- **Problems:** Sheet stale
- **Action:** Update sheet
- **Priority:** N/A

### 57. Dashboard — Study streak (real data)

- **Claimed:** Not done / 0.0
- **Verified:** VERIFIED COMPLETE
- **Method:** Same as 56
- **Frontend:** streak + week_days
- **API:** `streak`, `streak_longest`, `last_active_date`, `week_days`
- **DB:** `study_activities`
- **Authz:** Owner
- **Tests:** `DashboardProgressTest`
- **Runtime:** Fields present
- **Problems:** Sheet stale
- **Action:** Update sheet
- **Priority:** N/A

### 58. Dashboard — Recent summaries / courses (real data)

- **Claimed:** Not done / 0.0
- **Verified:** VERIFIED COMPLETE
- **Method:** Live dashboard JSON
- **Frontend:** maps `recent_summaries` and `courses`
- **API:** recent 5 summaries; courses with counts. Seeded CS course + 2 summaries
- **DB:** real rows
- **Authz:** Owner
- **Tests:** `DashboardProgressTest`
- **Runtime:** Probe DASH 200
- **Problems:** Sheet stale
- **Action:** Update sheet
- **Priority:** N/A

### 59. Integrations — Lovable AI (summaries, questions, glossary, Ask AI)

- **Claimed:** Done / 1.0
- **Verified:** PARTIAL
- **Method:** Source
- **Frontend:** student study/ask
- **API:** Gemini/OpenAI via `SUMMARY_MODEL`, **not** Lovable
- **DB:** AI outputs
- **Authz:** See AI section
- **Tests:** Gemini/OpenAI fakes
- **Runtime:** No keys
- **Problems:** Naming drift; Lovable is editor MCP only
- **Action:** Rename in the sheet
- **Priority:** P3

### 60. Integrations — Google OAuth

- **Claimed:** Done / 1.0
- **Verified:** NOT TESTABLE
- **Method:** Same as row 4
- **Frontend:** same
- **API:** same
- **DB:** same
- **Authz:** same
- **Tests:** same
- **Runtime:** No credentials
- **Problems:** Duplicate row
- **Action:** Staging
- **Priority:** P1

### 61. Integrations — Google Calendar API

- **Claimed:** Done / 1.0
- **Verified:** NOT TESTABLE
- **Method:** Same as row 39
- **Frontend:** same
- **API:** same
- **DB:** same
- **Authz:** same
- **Tests:** sync fakes
- **Runtime:** disconnected
- **Problems:** Duplicate of 39
- **Action:** Staging
- **Priority:** P2

### 62. Integrations — Google Drive

- **Claimed:** Partial / 0.5
- **Verified:** PARTIAL
- **Method:** Status API + source
- **Frontend:** `/drive`
- **API:** status/files/disconnect. Probe `connected: false`
- **DB:** scopes
- **Authz:** Authenticated
- **Tests:** Limited
- **Runtime:** Status only
- **Problems:** Import-to-lecture not proven; email field (AUD-P2-011)
- **Action:** Staging list
- **Priority:** P2

### 63. Integrations — WhatsApp summaries

- **Claimed:** Not done / 0.0
- **Verified:** MISSING
- **Method:** Source
- **Frontend:** Hardcoded groups/summaries; coming soon
- **API:** None
- **DB:** None
- **Authz:** n/a
- **Tests:** None
- **Runtime:** n/a
- **Problems:** Nav still shows it
- **Action:** Hide until built
- **Priority:** P2

### 64. Integrations — Payments / checkout / webhooks

- **Claimed:** Not done / 0.0 / Excluded
- **Verified:** EXCLUDED FROM SCOPE
- **Method:** Source + Phase 1 webhook POST
- **Frontend:** `/checkout`
- **API:** fake checkout; unsigned webhook
- **DB:** `orders`, `plans`
- **Authz:** checkout authenticated; webhook **public**
- **Tests:** Impersonation blocks checkout
- **Runtime:** Webhook 200 stub
- **Problems:** Feature excluded; route still public and unsigned (`AUD-P1-003`, `AUD-P1-006`)
- **Action:** Disable/sign webhook; default `PAYMENTS_FAKE` false in production
- **Priority:** P1 (security of stub code, not product completion)

### 65. Integrations — Email notifications

- **Claimed:** Done / 1.0 / Auth emails only
- **Verified:** PARTIAL
- **Method:** Source + tests + forgot-password 500
- **Frontend:** notification prefs
- **API:** CRM HTTP for many types; Laravel mail for reset
- **DB:** `notifications`
- **Authz:** n/a
- **Tests:** 21 email-related failures under local flag
- **Runtime:** CRM disabled; reset 500
- **Problems:** Claim “auth emails only” is false; auth email is the broken one
- **Action:** Fix reset; isolate PHPUnit
- **Priority:** P1 for recovery (`AUD-P1-001`); P2 for dual stacks (`AUD-P2-030`)

### 66. Infrastructure — Laravel API on api.talimi.co, nginx/Forge deploy

- **Claimed:** Done / 1.0
- **Verified:** NOT TESTABLE
- **Method:** Code default URL only
- **Frontend:** default API host
- **API:** This audit used localhost:8000
- **DB:** unknown in prod
- **Authz:** n/a
- **Tests:** n/a
- **Runtime:** Production not called
- **Problems:** Cannot verify Forge/nginx
- **Action:** External smoke against api.talimi.co (later)
- **Priority:** P2

### 67. Infrastructure — CORS for *.talimi.co + Lovable preview

- **Claimed:** Done / 1.0
- **Verified:** VERIFIED COMPLETE
- **Method:** `config/cors.php` read
- **Frontend:** SPA origins
- **API:** origins + patterns `*.talimi.co`, `*.lovable.app`, `*.lovableproject.com`, localhost 8080/3000, capacitor
- **DB:** n/a
- **Authz:** n/a
- **Tests:** None
- **Runtime:** Config evidence only (sufficient for this claim)
- **Problems:** No 5173; Reverb origins `*` separately
- **Action:** Restrict Reverb
- **Priority:** N/A

### 68. Infrastructure — Queue worker (timeout 1800)

- **Claimed:** Done / 1.0
- **Verified:** PARTIAL
- **Method:** Job property + local worker
- **Frontend:** n/a
- **API:** `ProcessLectureJob::$timeout = 1800`
- **DB:** `jobs` table
- **Authz:** n/a
- **Tests:** Queue faked in many tests
- **Runtime:** `queue:work` starts; audit used timeout 30
- **Problems:** Production worker command not seen (AUD-P1-007)
- **Action:** Verify Forge
- **Priority:** P1

### 69. Infrastructure — Automated tests (PHP/frontend/E2E)

- **Claimed:** Partial / 0.15 / A few PHP tests only
- **Verified:** PARTIAL
- **Method:** `php artisan test` + glob
- **Frontend:** **zero** tests; no npm test script
- **API:** 375 PHP tests, 351 passed, 24 failed
- **DB:** sqlite memory
- **Authz:** n/a
- **Tests:** This row *is* the tests
- **Runtime:** Full suite run in Phase 1
- **Problems:** PHP volume is more than “a few”; frontend/E2E missing; suite leaks `.env`
- **Action:** Isolate PHPUnit; add UI tests later
- **Priority:** P2

### 70. Excluded / Later — Student levels & perks

- **Claimed:** Not done / 0.0 / Excluded
- **Verified:** EXCLUDED FROM SCOPE
- **Method:** Scope decision
- **Frontend:** `users.level` may display
- **API:** no perks engine reviewed
- **DB:** `users.level` integer
- **Authz:** n/a
- **Tests:** n/a
- **Runtime:** n/a
- **Problems:** Column exists; product feature excluded
- **Action:** None
- **Priority:** N/A

---

## Keyword search (not used as sole classification)

Repository search (application `src/` + `backend/app`, not `node_modules`/`vendor`) for TODO/FIXME/HACK/mock/stub/fake/placeholder/coming soon/not implemented/`dangerouslySetInnerHTML`/`dd(`/`dump(`:

| Hit | Disposition |
|---|---|
| WhatsApp “coming soon” | Confirms MISSING |
| `community-data.ts` in-memory reports | PARTIAL community |
| `PAYMENTS_FAKE` / webhook stub comments | Excluded as a product feature; public unsigned webhook remains a P1 security risk |
| `signup.tsx` payout placeholder | PARTIAL onboarding |
| Input `placeholder=` attributes | Normal UI, ignored |
| `dangerouslySetInnerHTML` in `chart.tsx` | Recharts styles, not user HTML |
| Summary `innerHTML` | XSS review |
| `console.error` in `ErrorComponent` | Debug only |
| No `TODO`/`FIXME` in `backend/app` | — |
| `localStorage` auth token | Documented |
| `env(` in Laravel config | Normal |

---

## Enough evidence for a final written audit?

Yes for claimed-vs-actual on **70/70 rows**, with live API proof on auth, CRUD, dashboard, admin, search, chatbot, IDOR samples, and provider gating. No for **browser UX** and **live Gemini/Google/CRM**. Phase 3 client reports use these normalized totals (13 / 43 / 2 / 1 / 9 / 2).
