# Architecture inventory

**Format:** Component | Technology | Location | Responsibility | Dependencies | Audit Notes  
**Date:** 2026-09-23  
**Statuses used:** VERIFIED COMPLETE | PARTIAL | MISSING | NONFUNCTIONAL | NOT TESTABLE | EXCLUDED FROM SCOPE

A UI route alone is not “implemented.” Notes record what the code *is*, not a Phase 2 feature verdict.

---

## Platform / runtime

| Component | Technology | Location | Responsibility | Dependencies | Audit Notes |
|---|---|---|---|---|---|
| Frontend app | React 19, TanStack Start, Vite 8 | repo root `package.json`, `vite.config.ts`, `src/` | Student / mentor / admin / marketing UI | Node 22, npm, `VITE_*` | Dev/build **NONFUNCTIONAL** on Windows (`@lovable.dev/mcp-js` path check). Default API is production if `VITE_API_BASE_URL` unset (`src/lib/api.ts`). |
| Lovable Vite config | `@lovable.dev/vite-tanstack-config` 2.13.1 | `vite.config.ts` | Dev server port 8080, TanStack/Nitro plugins | Lovable MCP plugin | Port **8080** collides with Reverb example port. |
| Lovable MCP | `@lovable.dev/mcp-js` | `vite.config.ts`, `src/lib/mcp/`, `src/routes/[.mcp]/` | Editor tools, OAuth consent route | Supabase env in root `.env` | **EXCLUDED FROM SCOPE** of student product; blocks Windows Vite. |
| Backend API | Laravel 13.26.1, PHP 8.3 | `backend/` | JSON API `/api/v1` | Composer, SQLite/MySQL, queue worker | Docs still say Laravel 11. Local API **VERIFIED COMPLETE** for serve/migrate/seed/login. |
| Mobile wrapper | Capacitor 8 | `mobile/` | Native WebView of production site | iOS/Android toolchains | `capacitor.config.ts` loads `https://beta.talimi.co`. Local stack **NOT TESTABLE**. |
| Local database | SQLite | `backend/database/database.sqlite`, `DB_CONNECTION=sqlite` | Persist local data | `pdo_sqlite` | Migrate+seed **VERIFIED COMPLETE**. Docs prefer MySQL 8. |
| Queue | Laravel database queue | `jobs` / `failed_jobs`, `php artisan queue:work` | Lecture pipeline, calendar leftover, optional email | `DB_QUEUE_RETRY_AFTER=2000` | Worker process **VERIFIED COMPLETE** (idle). Jobs not exercised with AI. |
| Cache | Database cache | `cache` table, `CACHE_STORE=database` | Google OAuth state, generic cache | — | Architecture present. Redis unused locally. |
| Session | Database sessions | `sessions` table | Sanctum stateful + web | `SESSION_DRIVER=database` | SPA uses bearer tokens, not cookie login. |
| Scheduler | Laravel Schedule | `backend/routes/console.php` | Calendar sync, prune uploads | `schedule:work` / cron | `schedule:list` **PASS**. Process not left running. |
| Realtime server | Laravel Reverb 1.11 | `backend/config/reverb.php` | Websocket fan-out | `REVERB_*` | Process **PASS** on 8081. Browser subscribe **NOT TESTABLE**. |

---

## Frontend modules

| Component | Technology | Location | Responsibility | Dependencies | Audit Notes |
|---|---|---|---|---|---|
| Router | TanStack Router file routes | `src/routes/*`, `src/router.tsx` | URL map, SSR head | `routeTree.gen.ts` | ~70 page files. `/booking` redirects to `/mentors`. |
| Root providers | React context | `src/routes/__root.tsx` | QueryClient, Auth, i18n, notifications, toaster | — | `tsc` **FAIL**: ErrorComponent typing. |
| HTTP client | `fetch` wrapper | `src/lib/api.ts` | Bearer, errors, list unwrap | `VITE_API_BASE_URL` | Production fallback. 401 clears token. |
| Auth state | React context | `src/lib/auth.tsx` | Login/logout/me/impersonation | `api.ts`, QueryClient | Login against local API **VERIFIED COMPLETE**. |
| Route role helpers | TS functions | `src/lib/auth-routes.ts` | Post-login destination | User.role | Student onboarding → `/profile/edit`. |
| App chrome | React | `src/components/app/AppShell.tsx` | Nav, auth gate, mentor lock | `useAuth` | Primary client authorization. Duplicate admin Processing items. |
| Student API | TS module | `src/lib/student-api.ts` | Learning-domain calls | `api.ts` | Wide coverage; dashboard page does not use React Query. |
| Mentor / session API | TS module | `src/lib/mentor-api.ts`, `src/lib/sessions-api.ts` | Marketplace + bookings | `api.ts` | Depends on `provider_plan_active` for listing. |
| Forum API | TS module | `src/lib/forum-api.ts` | Threads/replies/reactions | `api.ts` | Used by `Forum.tsx`. |
| Admin API | TS module | `src/lib/admin-api.ts` | Admin resources | `api.ts` | |
| Google client | Popup / Capacitor Browser | `src/lib/google-api.ts` | OAuth, Drive, Calendar | Backend Google routes | **NOT TESTABLE LOCALLY**. |
| Upload manager | Module store | `src/lib/upload-manager.ts` | Chunked + offline uploads | IndexedDB helper, `student-api` | Architecture present; AI result **NOT TESTABLE**. |
| Offline recordings | IndexedDB | `src/lib/offline-recordings.ts` | Persist uploads offline | Browser | |
| Video convert | `@ffmpeg/ffmpeg` | `src/lib/video-to-audio.ts` | Client video → audio | WASM | Not executed this phase. |
| Realtime client | laravel-echo + pusher-js | `src/lib/realtime.ts` | Reverb connection | `VITE_REVERB_*` | Needs key + token. |
| Notification socket | Echo listener | `src/lib/notifications-socket.ts` | `user.{id}` | Reverb | |
| Chat socket | Echo listener | `src/lib/chat-socket.ts` | `conversation.{id}` | Reverb | Poll fallback exists. |
| i18n | Custom dictionaries | `src/lib/i18n.tsx`, `src/lib/i18n/*` | en / ar / he + RTL | User locale | Completeness **NOT TESTABLE** without UI. |
| Forms | RHF + zod (sparse) | `src/components/ui/form.tsx`, a few routes | Client validation | — | **PARTIAL** adoption. |
| React Query | TanStack Query 5 | `src/router.tsx`, selected routes | Cached fetches | Auth token | **PARTIAL** — many student pages use `useEffect`. |
| Marketing shell | React | `src/components/marketing/*` | Public site chrome | i18n | Pages exist; content vs CMS **PARTIAL** (blog has API). |
| WhatsApp page | Hardcoded arrays | `src/routes/whatsapp-summaries.tsx` | Design / coming soon | None | **MISSING** backend. Do not mark complete later. |
| Community groups dummy | Static data | `src/lib/community-data.ts` | Group cards, report reasons | `communities.$id.tsx` | Forum tab is API-backed; group pages **PARTIAL**. |
| Calendar dummy | Static week | `src/lib/calendar-data.ts` | Design sessions | — | Confirm live calendar page uses `calendarApi`. |
| Feedback dummy | Static reviews | `src/lib/feedback-data.ts` | Design tables | — | Confirm review UIs use `/reviews`. |
| Mobile detect | Capacitor globals | `src/lib/mobile-app.ts` | Native chrome / OAuth | Capacitor | |
| Lovable errors | `window.__lovableEvents` | `src/lib/lovable-error-reporting.ts` | Editor error capture | Lovable runtime | |

---

## Backend HTTP / domain

| Component | Technology | Location | Responsibility | Dependencies | Audit Notes |
|---|---|---|---|---|---|
| Route table | Laravel | `backend/routes/api.php` | 203 `/api/v1` routes | Sanctum, throttle | `route:list` **PASS**. |
| Auth controller | Laravel | `AuthController.php` | Register, login, logout, me, onboarding, reset | Sanctum, `Password` broker | Login **VERIFIED**. Reset email path **PARTIAL**. |
| Google auth | Socialite | `GoogleAuthController.php` | OAuth login, Drive/Calendar consent | `GOOGLE_*`, cache | **NOT TESTABLE LOCALLY**. |
| Profile | REST | `ProfileController.php` | Update, avatar, password, delete | Policies / impersonation middleware | Password/delete blocked while impersonating. |
| Dashboard | Aggregator | `DashboardController.php` | Stats, streak, recent summaries | Study services | Local GET with token **PASS** (2 summaries). Unauth GET **NONFUNCTIONAL** (500 login route). |
| Lectures | REST + jobs | `LectureController.php`, `LectureUploadController.php` | Upload, poll, retry, archive | `ProcessLectureJob`, quota | Chunked design present. AI **NOT TESTABLE**. |
| Process lecture | Queue job | `ProcessLectureJob.php` | Transcribe → summarize → cards | `AiService`, 1800s timeout | Writes `content_html`; test expects null. |
| Summaries | REST | `SummaryController.php` | CRUD, move, share, PDF | Purify, dompdf | Share/PDF not live-tested. |
| Ask AI / assistant | REST + Gemini/OpenAI | `AskAiController.php`, `AssistantController.php` | Q&A, saved chats | `AiService` | **NOT TESTABLE LOCALLY**. |
| Courses / books / folders | REST | matching controllers | Student library | Policies | Architecture present. |
| Flashcards / quizzes | REST | deck/card/quiz controllers | Study tools | AI for generate | PUT card validation **PARTIAL** (test 422 vs 200). |
| Glossary | REST | `GlossaryController.php` | Terms + generate | AI | |
| Study / SRS | REST | `StudyController.php`, `SpacedRepetitionService.php` | Due cards, review | study tables | |
| Search | REST | `SearchController.php` | Cross-content search | — | |
| Forum | REST | `ForumController.php` | Community discussions | forum tables | No ForumPolicy; scoped in controller. |
| Mentors public | REST | `MentorController.php` | Directory + slots | `publiclyVisible` | Local list **empty** after seed (plan flag). |
| Mentor self | REST | `MentorProfileController.php` | Profile, cert, availability | role mentor/admin | |
| Sessions / reviews | REST | `SessionController.php`, `SessionReviewController.php` | Bookings, feedback | calendar jobs | |
| Messages | REST + broadcast | `MessageController.php` | Inbox + poll | Reverb event | |
| Calendar (local) | REST | `CalendarEventController.php` | Student events | optional Google push | |
| Google Calendar/Drive | REST | `GoogleCalendarController.php`, `GoogleDriveController.php` | Sync / files | Google tokens | **NOT TESTABLE LOCALLY**. |
| Notifications | REST + event | `NotificationController.php`, `AppNotificationCreated` | In-app + socket | EmailService optional | |
| Checkout | REST stub | `CheckoutController.php`, `PaymentService.php` | Fake pay | `PAYMENTS_FAKE` | Real gateway **MISSING**. |
| Webhook | Public stub | `WebhookController.php` | `POST /public/webhooks/payments` | none | No signature. Local POST 200. |
| Blog | REST | `BlogController.php` | Public + admin CMS | `blog_posts` | |
| Chatbot | REST | `ChatbotController.php`, `AdminChatbotController.php` | Guided assistant tree | seed | Seeded. |
| Support reports | REST | `SupportReportController.php` | In-app bug reports | screenshots on disk | |
| Student verification | REST | `StudentVerificationController.php` | Enrolment proof → price | admin approve | |
| Impersonation | REST | `ImpersonationController.php` | Admin support login | 60 min token, logs | Tests exist; not live-run. |
| Admin platform | REST | `AdminController.php` + admin* | Users, orders, content, stats | `authorizeAdmin()` | **No route middleware.** |
| Colleges / plans | REST | `CollegeController.php`, `PlanController.php` | Public reference | seeders | Local GET **PASS**. |

---

## Backend supporting layer

| Component | Technology | Location | Responsibility | Dependencies | Audit Notes |
|---|---|---|---|---|---|
| Form requests | Laravel | `backend/app/Http/Requests/` (23) | Input rules | — | Not 1:1 with routes. |
| API resources | JsonResource | `backend/app/Http/Resources/` | Response shape | — | Mixed list envelopes; FE normalizes. |
| Policies | Laravel | 7 files under `Policies/` | Ownership | AuthServiceProvider | Forum/session/admin uncovered. |
| Impersonation guard | Middleware | `BlockDuringImpersonation.php` | Block password/billing | Sanctum abilities | |
| Rate limiters | Laravel | `AppServiceProvider.php` | Upload vs chunk budgets | — | |
| CORS | fruitcake/php-cors | `config/cors.php` | Browser origins | — | 8080 + 3000 only for localhost. |
| Sanctum | laravel/sanctum 4 | `config/sanctum.php` | Tokens | — | `expiration` null. |
| AI facade | PHP | `AiService.php` | Provider switch | Gemini / OpenAI | Default Gemini. |
| Gemini | HTTP | `GeminiService.php` | Transcribe via Files API, generateContent | `GEMINI_*` | **NOT TESTABLE LOCALLY**. |
| OpenAI | HTTP | `OpenAiService.php` | Whisper/chat path | `OPENAI_*` | **NOT TESTABLE LOCALLY**. |
| Files | Flysystem local | `FileService.php`, `private` disk | Lecture/book/cert storage | MIME/finfo | |
| PDF | barryvdh/laravel-dompdf | `PdfService.php` | Summary export | — | |
| Markdown / HTML | league/commonmark + Purify | `MarkdownService.php`, `config/purify.php` | Render + sanitize | — | Allowlist disagrees with SPEC/test. |
| Email | HTTP client | `EmailService.php` | WebXceed CRM | `TALIMI_EMAIL_*` | Disabled locally. Default key committed in example/config — value omitted here. |
| Payments | PHP | `PaymentService.php` | Fake order/subscription | `PAYMENTS_FAKE` | |
| Google | Socialite + HTTP | `GoogleService.php`, `GoogleCalendarService.php` | Tokens, Drive, sync | Google Cloud project | |
| Slots | PHP | `MentorSlotService.php` | Bookable times | timezone, exceptions | |
| Provider access | PHP | `ProviderAccess.php` | Listing + plan | `provider_plan_active` | Explains empty `/mentors`. |
| Queue health | PHP | `QueueHealth.php` | Admin processing | jobs table | |
| Seeders | Laravel | `database/seeders/*` | Demo data | — | Student/admin **PASS**. Mentor not publicly listed. |
| Feature tests | PHPUnit 12 | `backend/tests/Feature/*` | Contract tests | in-memory SQLite | 351/375 pass; 24 fail (see env report). |
| Health | Laravel | `/up` | Process liveness | — | HTTP 200 **PASS**. |

---

## Database

| Component | Technology | Location | Responsibility | Dependencies | Audit Notes |
|---|---|---|---|---|---|
| Users | Eloquent | `users` + add-field migrations | Identity, role, locale, Google tokens, provider plan | colleges, majors | No `deleted_at` despite spec soft-delete. |
| Learning graph | Eloquent | courses, books, lectures, summaries | Core student product | private files | Missing spec index `(lectures.user_id, status)`. |
| Study tools | Eloquent | folders, decks, flashcards, quizzes, glossary, study_* | Practice | summaries | |
| Billing | Eloquent | plans, subscriptions, orders, usage_counters | Quota + fake pay | — | Missing spec index `(orders.user_id, status)`. |
| AI log | Eloquent | `ai_requests` | Cost tracking | lectures | |
| Marketplace | Eloquent | mentor_* , mentor_sessions, reviews | Mentors | `provider_plan_active` | |
| Messaging | Eloquent | conversations, conversation_messages | Chat | Reverb | |
| Forum | Eloquent | forum_* | Community | — | |
| Calendar sync | Eloquent | calendar_events, google sync / busy | Planner | Google | |
| Notifications | Eloquent | notifications | In-app | broadcast | |
| CMS / ops | Eloquent | blog_posts, chatbot_*, impersonation_logs, support_reports, student_verifications | Admin | — | |
| Tokens | Sanctum / password | `personal_access_tokens`, `password_reset_tokens` | Auth | — | |

---

## External systems

| Component | Technology | Location | Responsibility | Dependencies | Audit Notes |
|---|---|---|---|---|---|
| Gemini | Google AI | `config/services.php` `gemini` | Default AI pipeline | API key, model ids | **NOT TESTABLE LOCALLY** |
| OpenAI | OpenAI API | `config/services.php` `openai` | Alternate AI | API key, 25MB cap | **NOT TESTABLE LOCALLY** |
| Google Identity | OAuth 2 | Socialite `google` | Login + consent | Client id/secret, redirect | **NOT TESTABLE LOCALLY** |
| Google Drive | Drive API | `GoogleDriveController` | List files | extra scopes | **NOT TESTABLE LOCALLY** |
| Google Calendar | Calendar API | sync job + schedule | Two-way busy/events | extra scopes | **NOT TESTABLE LOCALLY** |
| WebXceed email | HTTP JSON | `EmailService` | Transactional mail | CRM endpoint + key | Disabled locally; **NOT TESTABLE** without enabling production call |
| Laravel Mail | log/smtp | `MAIL_*`, Password reset | Reset notifications | — | Local `log` driver. Split from CRM emails. |
| Reverb | WebSocket | Reverb + Echo | Live notify/chat | matching keys/ports | Server up; client **NOT TESTABLE** |
| S3 | Flysystem s3 | `config/filesystems.php` | Unused cloud disk | AWS env | **MISSING** from local path |
| Fake payments | In-app | `PAYMENTS_FAKE` | Confirm without PSP | — | Live PSP **MISSING** |
| Payment webhook | Unauthenticated POST | `WebhookController` | Future PSP | none | Stub; no auth |
| Lovable cloud | Git + editor | `AGENTS.md`, `.lovable/` | Delivery | GitHub | Do not rewrite published history |
| Supabase | supabase-js | `src/lib/mcp/supabase.ts` | MCP auth/tools | Root `.env` keys | **EXCLUDED FROM SCOPE** of Laravel product |
| Production API | Hosted Laravel | `https://api.talimi.co/api/v1` | Default FE fallback | — | Must not be used for this audit |
| Production web | beta.talimi.co | Capacitor `server.url` | Mobile | — | **NOT TESTABLE** locally |

---

## Seeded local identities (for later Phase 2 sessions)

| Role | Email | Source | Notes |
|---|---|---|---|
| Student | `demo@talimi.app` | `DemoStudentSeeder` | Local login **VERIFIED**. 2 ready summaries. |
| Mentor | `mentor@talimi.app` | `MentorSeeder` | Approved + listed, but **not** `provider_plan_active` → hidden from `GET /mentors`. |
| Admin | `admin@talimi.co` | `AdminSeeder` | Password from `ADMIN_SEED_*` env / seeder default. Not used for production. |

---

## Inventory gaps to carry into Phase 2

1. Obtain `Talimi_Project_Status.xlsx` — claimed vs actual comparison is otherwise **MISSING**.  
2. Frontend must boot (Windows MCP path issue or POSIX host) before UI traces.  
3. Do not classify WhatsApp, static community groups, or dummy calendar/feedback as complete.  
4. Trace password-reset **email content and URL** (`FRONTEND_URL` vs Laravel default).  
5. Trace `DELETE /profile` vs missing `deleted_at`.  
6. Confirm every admin method calls `authorizeAdmin()`.  
7. Re-run PHPUnit with `TALIMI_EMAIL_ENABLED` isolated in `phpunit.xml` before treating email tests as product failures.
