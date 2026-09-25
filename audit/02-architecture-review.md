# Phase 1 — Architecture Review

**Project:** Talimi  
**Audit date:** 2026-09-23  
**Basis:** live source + local API run. A UI page is **not** treated as a working feature.  
**Claimed-status spreadsheet:** MISSING from this checkout. Nothing below is “complete” just because a plan or page exists.

Companion file: `audit/architecture-inventory.md`.

---

## 1. System shape

Talimi is a **split stack**:

```
Browser / Capacitor WebView
        │  fetch + Sanctum bearer (localStorage `talimi.auth.token`)
        │  optional Echo/Reverb websocket
        ▼
TanStack Start (Vite) SPA/SSR frontend     Capacitor wrapper (production URL only)
        │
        ▼
Laravel 13 JSON API  prefix /api/v1
        │
        ├── SQLite (local) / MySQL (docs/prod)
        ├── database queue  → ProcessLectureJob, calendar sync, optional email
        ├── private local disk (lectures, books, certificates, PDFs)
        ├── Gemini or OpenAI
        ├── Google OAuth + Drive + Calendar
        ├── WebXceed HTTP email (not Laravel Mail for notifications)
        └── Laravel Reverb (private channels user.{id}, conversation.{id})
```

Evidence: `src/lib/api.ts`, `src/lib/auth.tsx`, `src/lib/realtime.ts`, `backend/routes/api.php`, `backend/bootstrap/app.php` (`apiPrefix: 'api/v1'`), `backend/composer.json` (`laravel/framework: ^13.8`).

**Lovable** is a delivery/editor integration (git sync, MCP plugin, error reporting), not the student data store. **Supabase** appears only in Lovable MCP tooling (`src/lib/mcp/supabase.ts`) and a committed root `.env`. The product API is Laravel.

---

## 2. Frontend architecture

### 2.1 Framework and structure

| Topic | Implementation | Evidence |
|---|---|---|
| Runtime | TanStack Start + Vite 8, React 19 | `package.json`, `vite.config.ts` |
| Routing | File-based routes in `src/routes/` | `src/routes/README.md`, `src/router.tsx` (`routeTree.gen.ts`) |
| Root shell | `__root.tsx`: QueryClient, Auth, Notifications, I18n, mobile chrome, toaster | `src/routes/__root.tsx` |
| Config | `@lovable.dev/vite-tanstack-config` (port **8080**) + `mcpPlugin()` | `vite.config.ts`, `node_modules/@lovable.dev/vite-tanstack-config` |
| Path alias | `@/*` → `src/*` | `tsconfig.json` |

**Local status:** `npm run dev` and `npm run build` are **NONFUNCTIONAL** on Windows because `@lovable.dev/mcp-js` rejects mixed `C:/` vs `C:\` paths. Architecture below is from source inspection, not a running UI.

### 2.2 Routes (file → URL)

Public / marketing: `/`, `/about`, `/how-it-works`, `/features`, `/pricing`, `/faq`, `/blog`, `/contact`, `/support`, `/terms`, `/privacy`.

Auth: `/login`, `/signup`, `/forgot-password`, `/reset-password`, `/auth/callback`.

Student app (gated by `AppShell` session, not by TanStack `beforeLoad` on most pages): `/dashboard`, `/record`, `/summaries`, `/summaries/$id`, `/courses`, `/books`, `/folders`, `/study`, `/calendar`, `/drive`, `/community`, `/communities/$id`, `/mentors`, `/mentors/$id`, `/sessions`, `/messages`, `/notifications`, `/profile`, `/profile/edit`, `/profile/settings`, `/checkout`, `/whatsapp-summaries`.

Mentor: `/mentor`, `/mentor/sessions`, `/mentor/students`, `/mentor/messages`, `/mentor/reviews`, `/mentor/earnings`, `/mentor/profile`, `/mentor/settings`.

Admin: `/admin`, `/admin/users`, `/admin/mentors`, `/admin/list`, `/admin/orders`, `/admin/summaries`, `/admin/summaries/$id`, `/admin/processing`, `/admin/reviews`, `/admin/feedbacks`, `/admin/colleges`, `/admin/majors`, `/admin/blog`, `/admin/community`, `/admin/chatbot`. Duplicate “Processing” nav entries exist in `AppShell` (`/admin/processing` twice).

Other: `/booking` **redirects to `/mentors`** (`src/routes/booking.tsx`). Lovable/MCP routes under `[.mcp]`, `[.well-known]`, `[.]lovable.oauth.consent`, `mcp.ts`.

### 2.3 API clients

Central transport: `src/lib/api.ts`.

- Default base: `import.meta.env.VITE_API_BASE_URL || "https://api.talimi.co/api/v1"`
- Bearer from `localStorage` key `talimi.auth.token`
- Unwraps `{ data }` and named list wrappers (`toList`, `toItem`)
- 401 clears the token
- `apiDownload` for PDFs

Domain modules (not a generated SDK):

| Module | Path | Talks to |
|---|---|---|
| Auth | `src/lib/auth.tsx` | `/auth/login`, `/auth/me`, `/auth/logout`, impersonation |
| Student | `src/lib/student-api.ts` | dashboard, courses, lectures, summaries, folders, books, decks, quizzes, glossary, ask/assistant, checkout |
| Mentors / sessions | `src/lib/mentor-api.ts`, `src/lib/sessions-api.ts` | marketplace + bookings |
| Forum | `src/lib/forum-api.ts` | `/forum/*` |
| Admin | `src/lib/admin-api.ts`, `src/lib/admin.ts` | `/admin/*` |
| Google | `src/lib/google-api.ts` | OAuth popup / Capacitor Browser, Drive, Calendar |
| Notifications | `src/lib/notifications-api.ts` | `/notifications` |
| Chatbot | `src/lib/chatbot-api.ts` | `/chatbot/options` |
| Education | `src/lib/education-api.ts` | colleges / majors |
| Upload | `src/lib/upload-manager.ts` | chunked `/lectures/uploads/*` |

### 2.4 Authentication state

`AuthProvider` (`src/lib/auth.tsx`):

- On mount, if a token exists, GET `/auth/me`
- Login requires a non-empty `token` string, then `/auth/me`
- Logout POST `/auth/logout` and clears QueryClient
- Impersonation: `adoptSession` / `stopImpersonating` (`POST /auth/stop-impersonating`)
- Upload manager is given `refresh` so quota updates after a lecture lands

**Route protection is mostly client-shell, not router guards.** `AppShell` waits for `auth.loading`, then requires a session and checks `shellAccess` (student shell allows student|mentor|admin; mentor shell mentor|admin; admin shell admin only). Mentor feature pages additionally gate on `user.provider.active`. There is **no** equivalent `beforeLoad` on `/dashboard` (`src/routes/dashboard.tsx` only sets `head` + `component`). Direct URL access still renders the shell’s sign-in card rather than a hard redirect.

### 2.5 React Query / data fetching

`QueryClient` is created per router in `src/router.tsx` and provided in `__root.tsx`.

Usage is **inconsistent**:

- React Query: community, calendar, drive, blog, many admin pages, assistant conversations
- Ad-hoc `useEffect` + `useState`: student dashboard (`dashboard.tsx` calls `studentApi.dashboard()` directly)

There is no shared query-key convention across the student surface. `src/lib/student-refresh.ts` exists to poke other screens after mutations.

### 2.6 Forms and validation

Dependencies: `react-hook-form`, `@hookform/resolvers`, `zod`, `src/components/ui/form.tsx`.

Observed usage of `useForm` / `zod` is **sparse** (signup, reset-password, checkout, a few others). Many app forms are uncontrolled inputs + manual `apiRequest`. Client validation is **PARTIAL** relative to the dependency set.

### 2.7 Global state

| Store | Mechanism | Location |
|---|---|---|
| Session | React context | `src/lib/auth.tsx` |
| i18n | React context, dictionaries split under `src/lib/i18n/` | `src/lib/i18n.tsx`, `src/lib/i18n-app.ts` |
| Notifications | React context + poll/socket | `src/lib/notifications-store.tsx` |
| Uploads | module singleton + `useSyncExternalStore` | `src/lib/upload-manager.ts` |
| Locale document dir | `LocaleSync` | `src/components/app/LocaleSync.tsx` |
| Chrome visibility | `ui-chrome` | `src/lib/ui-chrome.ts` |

No Redux / Zustand.

### 2.8 Internationalization

Custom dictionaries, languages `en` | `ar` | `he` (`LANGUAGES` in `src/lib/i18n.tsx`). RTL via `dir`. User locale also lives on `users.locale` (backend enum). Completeness of every string is **not verified** in this phase (no running UI). Architecture is **PARTIAL** (custom, large, split files).

### 2.9 Realtime

`src/lib/realtime.ts` builds Laravel Echo (`broadcaster: "reverb"`) when both a Sanctum token and `VITE_REVERB_APP_KEY` exist. Auth endpoint: `${API_BASE_URL}/broadcasting/auth`.

Consumers:

- `src/lib/notifications-socket.ts` — private `user.{id}`, event `.notification.created`
- `src/lib/chat-socket.ts` — conversation channel

Fallback: HTTP poll exists (`GET /conversations/{id}/poll`, notification unread count). If Reverb is down, sockets report `unavailable` rather than crashing.

**Local status:** Reverb process started; browser subscribe **NOT TESTABLE** (frontend did not boot).

### 2.10 Upload handling

`src/lib/upload-manager.ts` + `src/lib/offline-recordings.ts` + `src/lib/video-to-audio.ts` (`@ffmpeg/ffmpeg` in the browser).

- Max 150MB (matches `LECTURE_MAX_UPLOAD_SIZE` default)
- 5MB chunks, 4 retries, abort controllers
- Optional reference book upload first
- Offline IndexedDB queue when `navigator.onLine === false`
- Polls `studentApi.lecture` for processing progress
- Live recording UI lives in `src/routes/record.tsx` (MediaRecorder). Phase-1 written spec said live recording was out of scope; the **UI and upload path exist in source**. End-to-end with AI is **NOT TESTABLE** without keys.

### 2.11 Error handling

- `ApiError` with `status`, `code`, `errors`, `retryAfter`
- Root `ErrorComponent` reports to Lovable (`reportLovableError` → `window.__lovableEvents`)
- Toasts via `sonner`
- Many student pages have explicit load/error cards (e.g. dashboard)

`npx tsc --noEmit` fails because `ErrorComponent` types `error` as `Error` instead of `unknown` (`src/routes/__root.tsx`).

### 2.12 Mobile / Capacitor

| Piece | Location | Notes |
|---|---|---|
| Detection | `src/lib/mobile-app.ts` | `?talimi_app=1`, `window.Capacitor`, localStorage marker |
| Chrome | `src/components/app/MobileAppControls.tsx` | |
| Native Google | `@capacitor/browser` in `google-api.ts` | |
| Wrapper app | `mobile/` | `server.url = https://beta.talimi.co/login?talimi_app=1`, allowlist `beta.talimi.co`, `api.talimi.co` |

The mobile project is a **production WebView**, not a local-dev client. Local Capacitor against `localhost` is **MISSING** from config.

### 2.13 Dummy / design-only frontend data still present

These modules are **not** proof of backend features:

| File | Used by | Status for later verification |
|---|---|---|
| `src/routes/whatsapp-summaries.tsx` | hardcoded `groups` / `summaries`; UI says coming soon | MISSING backend |
| `src/lib/community-data.ts` | `communities.$id.tsx` group-by-id, report reasons | PARTIAL (forum API is real; community “groups” look static) |
| `src/lib/calendar-data.ts` | static week of fake sessions | must confirm `/calendar` page uses `calendarApi` instead |
| `src/lib/feedback-data.ts` | static reviews | must confirm admin/mentor review pages use APIs |

---

## 3. Backend architecture

### 3.1 Application structure

Laravel 13, API-first.

| Layer | Location |
|---|---|
| HTTP API | `backend/app/Http/Controllers/Api/V1/` (48 controllers) |
| Form requests | `backend/app/Http/Requests/` (23 classes — **not** one per endpoint) |
| Resources | `backend/app/Http/Resources/` |
| Models | `backend/app/Models/` |
| Policies | 7 policies (Course, Book, Lecture, Summary, Folder, FlashcardDeck, Quiz) |
| Services | `backend/app/Services/` |
| Jobs | `ProcessLectureJob`, `SyncGoogleCalendarJob`, `SyncSessionToCalendarJob`, `SendNotificationEmailJob` |
| Events | `AppNotificationCreated`, `ConversationMessageSent` (both `ShouldBroadcastNow`) |
| Commands | `calendar:sync`, `lectures:prune-uploads`, `TestEmail` |
| Middleware | `BlockDuringImpersonation` aliased `not-impersonating` |
| Enums | `LectureStatus`, `UserRole`, `UserStatus`, `OrderStatus`, `SubscriptionStatus` |

Routing: `backend/bootstrap/app.php` — `api: routes/api.php`, `apiPrefix: 'api/v1'`, `throttleApi('60,1')`, `statefulApi()`, health `/up`.

CORS: `backend/config/cors.php` allows production hosts, Lovable patterns, `http://localhost:8080`, `http://localhost:3000`, `capacitor://localhost`. **No `localhost:5173`.** `supports_credentials: true`.

### 3.2 Controllers

Student/content: `Auth`, `Profile`, `Dashboard`, `WeeklyGoal`, `Course`, `Book`, `Lecture`, `LectureUpload`, `Summary`, `Folder`, `FolderItem`, `FlashcardDeck`, `Flashcard`, `Quiz`, `Glossary`, `AskAi`, `Assistant`, `Search`, `Study`.

Marketplace: `Mentor`, `MentorProfile`, `MentorEarnings`, `Session`, `SessionReview`, `Message`, `StudentDirectory`.

Google: `GoogleAuth`, `GoogleDrive`, `GoogleCalendar`, `CalendarEvent`.

Platform: `Notification`, `Checkout`, `Plan`, `College`, `Blog`, `Chatbot`, `Webhook`, `SupportReport`, `StudentVerification`, `Impersonation`.

Admin: `Admin`, `AdminMentor`, `AdminForum`, `AdminEducation`, `AdminChatbot`, `AdminStudentVerification`, `AdminSupportReport`.

**Authorization style:** admin endpoints call a private `authorizeAdmin()` (`abort_unless($request->user()?->role === 'admin')`). There is **no** `role:admin` route middleware. A new admin action that forgets the helper is reachable by any Sanctum user. Mentor writes are similarly controller-scoped.

### 3.3 Models and relationships (high level)

`User` is the hub: college/major, courses, books, lectures, folders, decks, quizzes, subscriptions, orders, usage, notifications, assistant conversations, calendar events, study activities, weekly goals, mentor profile, student verifications, impersonation helpers (`impersonatorId`, `isImpersonated`).

Lecture → unique Summary; Summary → shares, glossary, AI questions, flashcards.

MentorProfile → availability, exceptions, sessions.

Conversation → messages (student_id / mentor_id).

ForumThread → replies, reactions, reports.

### 3.4 Services

| Service | Responsibility |
|---|---|
| `AiService` | Facade; `SUMMARY_MODEL=gemini\|openai` |
| `GeminiService` / `OpenAiService` | Transcribe, summarize, flashcards, quiz, glossary, ask |
| `FileService` | Private disk storage, MIME checks |
| `LectureIntake` / `LectureRetry` / `AudioDurationProbe` | Upload + retry + duration (getID3 / optional FFmpeg) |
| `PdfService` / `MarkdownService` | Summary PDF / HTML |
| `PaymentService` | Fake checkout + verified-student price |
| `EmailService` | HTTP POST to WebXceed CRM; **not** `Mail::` |
| `NotificationService` | In-app rows + optional email job |
| `GoogleService` / `GoogleCalendarService` | OAuth tokens, Drive, two-way calendar |
| `MentorSlotService` | Slot generation minus exceptions |
| `SpacedRepetitionService` / `StudyActivityService` | Study tools |
| `ProviderAccess` | Mentor listing / plan gate |
| `QueueHealth` | Admin processing view |

### 3.5 Jobs, events, schedule

`ProcessLectureJob`: 3 tries, 60s backoff, **1800s timeout**, requires `DB_QUEUE_RETRY_AFTER=2000`. Stages: transcribe → summarize → create summary + flashcards → `ready` / `failed`. Writes `content_html` immediately (`MarkdownService::toHtml`) — contradicts `SPEC.md` and `SummaryRichTextTest`.

Schedule (`backend/routes/console.php`):

- `calendar:sync` every 15 minutes
- `lectures:prune-uploads` hourly

Events broadcast now (not queued): `AppNotificationCreated` on `user.{id}`; `ConversationMessageSent` on `conversation.{id}`.

### 3.6 Policies, middleware, validation, resources

Policies cover student-owned learning objects only. Forum, sessions, messages, mentors, admin records rely on query scoping + role checks.

`not-impersonating` wraps password change, account delete, checkout. Impersonation tokens are 60 minutes and tagged `impersonated-by:{adminId}` (`ImpersonationController`).

FormRequest coverage is incomplete vs the 203-route surface. Admin user updates, many mentor writes, and Google endpoints validate inline.

API Resources exist for the main student/mentor DTOs. List shapes are mixed (`{data:[]}` vs named keys); the frontend normalizes both.

### 3.7 Auth / queues / filesystem / broadcasting

- Sanctum personal access tokens (`createToken('auth_token')`)
- `statefulApi()` is enabled, but the SPA uses **bearer**, not cookie login
- Queue: database
- Disks: `local`, `private` (`storage/app/private`), `public`, unused `s3`
- Broadcast default `reverb` (`backend/.env.example`)
- Channels: `backend/routes/channels.php`

Password reset uses Laravel `Password::sendResetLink` / `Password::reset` (`AuthController`). That path uses the **Laravel notification / mailer**, not `EmailService`. There is **no** `ResetPassword::createUrlUsing` in `app/`. `FRONTEND_URL` is used by `EmailService` and Google callback, not clearly by the stock reset notification. Architecture for reset-email **PARTIAL**.

---

## 4. Database architecture

**52 migrations** applied cleanly on SQLite (see `audit/01-local-environment.md`).

### 4.1 Core tables (phase 1 spec + later)

`users`, `password_reset_tokens`, `sessions`, `cache`, `jobs`, `failed_jobs`, `personal_access_tokens`, `colleges`, `majors`, `college_major`, `courses`, `books`, `lectures`, `summaries`, `folders`, `folder_items`, `flashcard_decks`, `flashcards`, `quizzes`, `quiz_questions`, `quiz_attempts`, `plans`, `subscriptions`, `orders`, `usage_counters`, `ai_requests`.

### 4.2 Later domains

`forum_threads`, `forum_replies`, `forum_reactions`, `forum_reports`, `summary_shares`, `glossary_terms`, `mentor_profiles`, `mentor_availability`, `mentor_availability_exceptions`, `mentor_sessions`, `session_reviews`, `conversations`, `conversation_messages`, `blog_posts`, `notifications`, Google calendar link/busy tables, `chatbot_options`, `chatbot_greetings`, `impersonation_logs`, study progress tables, `support_reports`, `calendar_events`, `assistant_conversations`, `student_verifications`, `summary_ai_questions`.

User extras: Google tokens/scopes, `notification_preferences`, `provider_plan_active`, `archived_at` / progress columns on lectures, `content_html` on summaries.

### 4.3 Relationships and constraints

Foreign keys are generally present on the original 2024 migrations (`constrained()`, cascades on lecture/course). Later tables add indexes for common filters (notifications, sessions, mentors, forum category).

`summaries.lecture_id` is unique (one summary per lecture). `usage_counters` unique `(user_id, period)`.

### 4.4 Indexes — gaps vs written spec

`docs/backend-phase-1.md` asked for `lectures(user_id, status)` and `orders(user_id, status)`.  
`2024_01_01_000006_create_lectures_table.php` creates FKs only — **no composite `(user_id, status)`**. Same for orders. Individual later indexes exist on `archived_at` and processing heartbeat columns.

### 4.5 Enums / status fields

| Field | Values | Evidence |
|---|---|---|
| `users.role` | student, mentor, admin | migration + `UserRole` |
| `users.locale` | en, he, ar | migration |
| `users.status` | active, suspended | migration + `UserStatus` |
| `lectures.status` | uploaded, queued, transcribing, summarizing, ready, failed | `LectureStatus` |
| `lectures.language` | originally enum; later free text | `2026_09_03_000003_allow_free_text_lecture_language.php` |
| `subscriptions.status` | pending, active, canceled | `SubscriptionStatus` |
| `orders.status` | pending, paid, failed, canceled | `OrderStatus` |
| `mentor_profiles.verification_status` | pending, approved, rejected | marketplace migration |
| `quizzes.status` | processing, ready, failed | quiz generation migration |

### 4.6 Problematic / noteworthy schema decisions

1. **Duplicate migration timestamps** (`2026_09_10_000001` ×2, `2026_09_16_000001` ×2, `2026_09_17_000001` ×2). They applied on SQLite because class names differ; this is fragile on some deploy tooling.
2. **SQLite vs MySQL** — docs assume MySQL enums; local/default is SQLite. Enum changes required rebuild-style migrations (`allow_free_text_lecture_language`).
3. **Google tokens on `users`** — refresh/access tokens live on the user row (hidden from serialization). High-value secret storage in the primary user table.
4. **`provider_plan_active` on users** — marketplace visibility is this flag **plus** approval/listing. Seeder does not set it → public `/mentors` is empty after seed (verified locally).
5. **Purify allowlist drift** — `config/purify.php` `summary` set allows `div`/`span` + some styles; `SPEC.md` and a failing test say otherwise.
6. **Webhook table** — none; payments webhook is a controller stub.
7. **Soft-delete** — `DELETE /profile` is documented as soft delete in `docs/backend-phase-1.md`; `users` migration has no `deleted_at`. Actual delete behavior needs Phase 2 trace (not marked complete).

---

## 5. API map

`php artisan route:list --path=api/v1` → **203 routes**. Prefix `/api/v1`.

### 5.1 Public (no Sanctum)

| Area | Methods / paths |
|---|---|
| Auth | `POST /auth/register`, `/auth/login`, `/auth/forgot-password`, `/auth/reset-password` |
| Google | `GET /auth/google/redirect`, `GET /auth/google/callback`, `POST /auth/google/exchange`, `GET|POST /auth/google/signup` |
| Catalog | `GET /colleges`, `/colleges/{id}/majors`, `/majors`, `/plans`, `/blog`, `/blog/{slug}` |
| Mentors | `GET /mentors`, `/mentors/filters`, `/mentors/{slug}`, `/mentors/{slug}/slots` |
| Shared summary | `GET /public/summaries/{id}` |
| Signed book file | `GET /books/{id}/file` (`signed` middleware) |
| Payments stub | `POST /public/webhooks/payments` |

### 5.2 Authenticated (Sanctum)

Auth/session: logout, me, onboarding, stop-impersonating.  
Profile, student verification, notifications, dashboard, weekly goal, search, support reports.  
Courses, books, lectures (including chunked uploads + retry), summaries (CRUD, move, share, PDF, AI history).  
Folders / folder-items, decks / cards, quizzes / attempts, glossary / generate, ask, assistant chat + conversations.  
Forum threads/replies/reactions/reports.  
Mentor self-service + earnings.  
Sessions, reviews, conversations/messages (+ poll).  
Study due/stats/review.  
Calendar events + Google Drive/Calendar connect.  
Checkout store/confirm (`not-impersonating`).  
Broadcast auth `POST /broadcasting/auth`.

### 5.3 Admin (Sanctum + controller role check)

Stats, users CRUD, reset-usage, impersonate, impersonation logs, orders, unprocessed lectures, summaries, feedbacks, support reports, reviews, colleges/majors, blog, chatbot tree, forum moderation, mentor verification + certificate download, student verification + proof.

### 5.4 AI endpoints

| Path | Controller |
|---|---|
| Lecture pipeline (async job) | `LectureController` / `LectureUploadController` → `ProcessLectureJob` |
| `POST /ask` | `AskAiController` |
| `GET/DELETE /summaries/{id}/ai-history` | `AskAiController` |
| `POST /assistant/chat` + conversation CRUD | `AssistantController` |
| `POST /quizzes` | `QuizController` (throttle 10/min) |
| `POST /glossary/generate` | `GlossaryController` |
| Chatbot option tree | `ChatbotController` / `AdminChatbotController` |

Throttles: global 60/min; lecture uploads 10/min; chunks 600/min (`AppServiceProvider`).

### 5.5 Uploads

- Simple: `POST /lectures` multipart  
- Chunked: `POST /lectures/uploads` → `.../chunks` → `.../complete`  
- Books: `POST /books`  
- Avatar: `PUT /profile` (frontend also mentions POST + `_method=PUT` in docs)  
- Mentor certificate / student proof / support screenshots: dedicated endpoints  

Storage root: `storage/app/private` (`config/filesystems.php`).

### 5.6 Mentor / session / forum / calendar / notifications / webhooks

All have dedicated controllers and tables (see inventory). Payment webhook is an **unauthenticated stub** that logs the payload and may confirm an order if `payment_id` matches `orders.provider_ref`. No HMAC. **PARTIAL** / unsafe if exposed in production.

---

## 6. Authentication and authorization architecture

| Flow | Backend | Frontend | Local proof |
|---|---|---|---|
| Register | `POST /auth/register` (`RegisterRequest`: name, email, password confirmed, optional role student\|mentor) | `/signup` | NOT TESTED (seeder user used) |
| Login | `POST /auth/login` — 401 `INVALID_CREDENTIALS`, 403 `ACCOUNT_SUSPENDED`, token | `AuthProvider.login` | **VERIFIED COMPLETE** against seed (`demo@talimi.app`) |
| Logout | deletes current token | clears storage + QueryClient | architecture present; not re-tested |
| Me | user + plan + usage + impersonation + student_verification | `refresh()` | **VERIFIED COMPLETE** |
| Onboarding | `POST /auth/onboarding` | signup / profile edit | PARTIAL (not exercised) |
| Password reset | Laravel `Password` broker | `/forgot-password`, `/reset-password` | PARTIAL — mailer vs EmailService split; `FRONTEND_URL` wiring not confirmed in app code |
| Sanctum | bearer tokens, expiration null | `Authorization: Bearer` | VERIFIED COMPLETE for login path |
| Google OAuth | Socialite stateless + cache state | popup / Capacitor | NOT TESTABLE LOCALLY |
| Roles | column enum; frontend `dashboardRouteForUser` | student / mentor / admin shells | architecture present |
| Admin | `authorizeAdmin()` per controller | `AppShell role="admin"` | architecture present; no route middleware |
| Mentor | role + `ProviderAccess` + `publiclyVisible` | provider lock on gated paths | seeded mentor **not listed** (plan flag) |
| Impersonation | start/stop/logs; `BlockDuringImpersonation` | `ImpersonationBanner`, `adoptSession` | tests exist (`ImpersonationTest`); not live-exercised |

Email verification endpoints are **MISSING** from `routes/api.php` even though `users.email_verified_at` exists. A `/verify-email` **page** may exist in the original design brief only.

---

## 7. External architecture

| Integration | How it is wired | Local audit |
|---|---|---|
| **Gemini** | Default `SUMMARY_MODEL=gemini`; Files API for large audio; fallback model lists | NOT TESTABLE LOCALLY |
| **OpenAI** | Alternate driver; 25MB transcribe cap | NOT TESTABLE LOCALLY |
| **Google OAuth** | Socialite `google`; login + incremental Drive/Calendar scopes | NOT TESTABLE LOCALLY |
| **Google Calendar** | Two-way sync, budget `GOOGLE_CALENDAR_SYNC_BUDGET`, job + schedule | NOT TESTABLE LOCALLY |
| **Google Drive** | List/status/disconnect after extra consent | NOT TESTABLE LOCALLY |
| **Email** | `EmailService` → WebXceed CRM HTTP. Password reset uses Laravel mail (`MAIL_MAILER=log` locally) | Email API disabled; Laravel mail logged |
| **Reverb** | `BROADCAST_CONNECTION=reverb`; Echo client | Server PASS; client NOT TESTABLE |
| **File storage** | Local private disk; S3 config unused | Local disk VERIFIED (migrate/seed path) |
| **Payments / webhook** | `PAYMENTS_FAKE`; stub webhook | Fake path present; live gateway MISSING |
| **Lovable** | Git sync (`AGENTS.md`), MCP plugin, `__lovableEvents`, `.lovable/plan*` | Editor integration, not product backend |
| **Supabase** | MCP OAuth issuer + `supabase-js` client | EXCLUDED FROM product data path; leftover |
| **Capacitor** | `mobile/` production WebView | NOT TESTABLE as local |
| **FFmpeg** | Optional duration; browser ffmpeg for video→audio | CLI missing; WASM dep installed |

---

## 8. Cross-cutting observations (architecture only)

1. **Docs lag the code** — Laravel 11/MySQL/OpenAI-first specs vs Laravel 13/SQLite-default/Gemini-first implementation.  
2. **Frontend default talks to production API** — dangerous for local/dev.  
3. **Auth failure mode is HTML-redirect-shaped** — missing `login` route → 500 JSON, not 401.  
4. **Admin security is convention, not middleware.**  
5. **Marketplace seed does not satisfy the visibility query.**  
6. **React Query is not the student-app standard** — mixed fetching will complicate later verification.  
7. **WhatsApp summaries and some community group pages are still design data.**  
8. **Two email stacks** (CRM HTTP vs Laravel Password notification).  
9. **Complete local product is blocked on Windows** by Lovable MCP Vite plugin, independent of Laravel.

---

## 9. What Phase 2 must still trace

For each client requirement, Phase 2 must walk **Frontend → API → logic → DB/storage → authz → integration**. This phase only mapped the wiring.

Do **not** treat the following as VERIFIED COMPLETE yet: lecture AI, Google, email, payments, Reverb in the browser, WhatsApp, live recording quality, admin/mentor happy paths, password-reset email content, or anything that only has a screen.

**Missing input for Phase 2:** `Talimi_Project_Status.xlsx` (claimed status). Without it, requirement-by-requirement comparison cannot be completed as specified.
