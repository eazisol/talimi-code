# Talimi Phase 1 Frontend–Laravel Integration

## Goal

Connect the existing Talimi frontend to the Laravel API hosted at `https://talimi.qadralabs.com/api/v1`, while preserving all out-of-scope mentor, admin, community, booking, WhatsApp, Drive, and messaging screens as static designs.

Phase 1 includes the public website, student authentication/profile, file upload and AI summarization, summaries, courses, books, folders, flashcards, quizzes, dashboard data, and a fake checkout flow. Live browser recording remains excluded.

## Frontend implementation

### 1. API foundation and authentication

- Add a typed API client using a public `VITE_API_BASE_URL` configuration, defaulting to the production Laravel URL.
- Normalize Laravel success, validation, authentication, quota, and server error responses into consistent frontend errors.
- Add an authentication provider and TanStack Router context that loads `/auth/me`, persists the Sanctum bearer token, refreshes the current user after profile/plan changes, and clears protected query data on logout.
- Protect student routes with a pathless authenticated layout and redirect signed-out visitors to `/login` with redirect-back support.
- Keep landing, pricing, login, signup, forgot-password, password-reset, and public marketing routes accessible without authentication.
- Replace hardcoded student identity in the app shell/profile with the authenticated user, including avatar, initials, level, plan, locale, and logout.

### 2. Account and onboarding flows

- Wire email/password login, student registration, onboarding, logout, forgot-password, reset-password, profile editing, password change, and account deletion to Laravel.
- Load colleges and their available majors from the API during signup/profile editing instead of local storage.
- Persist the complete requested profile: name, email, phone, avatar, language, country, college, major, study year, role, level, and preferences.
- Add client-side Zod validation matching Laravel FormRequest constraints and display field-level `422` errors.
- Keep the service-provider signup design visible but do not submit provider onboarding in phase 1; clearly prevent an incomplete provider registration from appearing successful.
- Leave Google login inactive until the Laravel backend implements OAuth.

### 3. Student dashboard

- Replace hardcoded counts, activity, streak, weekly goal, recent summaries, plan usage, and profile greeting with `/dashboard` and `/auth/me` data.
- Preserve session/calendar widgets as static phase-one designs because booking and sessions remain out of scope.
- Add loading, empty, error, and retry states without changing the current visual direction.

### 4. Upload and AI summarization

- Make file upload the functional phase-one path and leave the live-recording UI present but unavailable.
- Load the student's courses, books, and quota from the API; create a course or upload a reference book through real endpoints.
- Submit multipart files to `POST /lectures` with course, lecture number, title, language, context, and optional book.
- Show real upload progress where available, then poll `GET /lectures/{id}` through queued, transcribing, summarizing, ready, and failed states.
- On completion, invalidate dashboard/summary/deck data and navigate to the generated summary; on failure, show the backend reason and allow retry/re-upload.
- Handle quota exhaustion and OpenAI rate/payment errors as distinct actionable states.

### 5. Summaries, courses, folders, and books

- Replace summary mocks with paginated/searchable API data and real processing statuses.
- Wire summary detail, inline content save, rename, move to course/folder, share-link creation, PDF download, and confirmed deletion.
- Load and manage courses and folders through their CRUD endpoints; use real folder highlights/items.
- Replace book mocks with upload, list, download/view, usage-by-summary, and confirmed delete operations.
- Use TanStack Query for caching and mutation invalidation so all affected screens stay synchronized.

### 6. Flashcards and quizzes

- Load decks and cards from `/decks`, including the auto-generated lecture deck linked from each summary.
- Wire manual deck/card creation, card editing, and deletion.
- Load quiz lists/details, generate a quiz from a summary or folder, and submit attempts/results.
- Keep glossary content derived from returned summary/deck data where available; do not invent persistence not supported by the API.

### 7. Plans and checkout stub

- Make Laravel `/plans` authoritative and use the agreed homepage pricing: Free, Student `$25/month`, and Service provider `$50/month + $1/session`.
- Add authenticated checkout and order-confirmation pages for the fake-payment phase-one flow.
- Wire upgrade/manage-plan actions to create an order, display its details, confirm the fake checkout, refresh `/auth/me`, and show success/error states.
- Keep provider checkout visible as a plan option, but do not unlock provider functionality in phase 1.

### 8. Validation and handoff

- Verify login/logout and protected-route redirects, signup/onboarding, password recovery, profile changes, upload/polling/failure/quota paths, summary CRUD, PDF/share, books, folders, decks, quizzes, and fake checkout.
- Test responsive desktop/mobile behavior and ensure static out-of-scope pages still render unchanged.
- Add a concise frontend environment/deployment guide covering the API base URL, CORS origin, bearer authentication, and backend deployment prerequisites.

## Required Laravel backend work

The backend agent still needs to implement and deploy the Laravel application described in `docs/backend-phase-1.md`. The frontend cannot become functional from the specification alone.

Before frontend integration can pass end-to-end tests, Laravel must provide:

- All `/api/v1` migrations, models, policies, FormRequests, Resources, controllers, routes, seeders, and feature tests from the specification.
- Sanctum bearer authentication with register, login, logout, current-user, forgot/reset-password, onboarding, complete profile, avatar upload, password update, and account deletion.
- A persisted profile/preferences shape supporting language, phone, avatar, country, college, major, study year, level, role, and notification preferences. Notification preferences are currently missing from the backend specification and need a column/table plus update endpoint.
- Public colleges/majors endpoints with college-major relationships.
- Private file storage, real MIME validation, upload limits, temporary download URLs, queue tables, a continuously running queue worker, and failed-job monitoring.
- OpenAI transcription, summary generation, automatic flashcard generation, retries, quota rollback on failure, and AI cost logging.
- Student-owned CRUD for courses, books, lectures, summaries, folders/items, decks/cards, quizzes/attempts, dashboard aggregates, plans, subscriptions, and orders.
- Summary share tokens and a public read-only shared-summary endpoint. The current specification creates a token but does not define the endpoint that consumes it.
- PDF generation with an authenticated download endpoint and correct Hebrew/Arabic font and RTL rendering.
- Notification-preference persistence; the current frontend has these controls but the backend specification has no matching fields/endpoints.
- Password-reset URLs configured to return users to the frontend `/reset-password` page.
- CORS configured for the preview, published, and eventual custom frontend origins; expose `Authorization`, allow multipart uploads, and rate-limit auth/upload routes.
- `PAYMENTS_FAKE=true` only outside real production payments, with the confirm endpoint disabled or replaced before accepting real money.

## Deployment requirements for `talimi.qadralabs.com`

- PHP 8.3, Composer, MySQL 8, HTTPS, a configured Laravel document root, and writable private storage.
- Environment values for database, app/frontend URLs, mail, OpenAI models/key, storage disk, queue connection, and fake-payment flag.
- `php artisan migrate --force`, seeders, storage permissions, configuration/route caching, and a Supervisor/systemd queue worker with automatic restart.
- A cron entry running Laravel's scheduler every minute.
- Web-server limits compatible with the chosen maximum upload size. A 500 MB upload requires matching PHP and reverse-proxy limits and may be fragile; production should strongly consider direct-to-object-storage multipart uploads as the next backend enhancement.
- HTTPS and API health checks before pointing the frontend production environment at the domain.

## API contract details to settle during implementation

- Return a consistent envelope and pagination metadata across all list endpoints.
- Return `/auth/me` with `user`, `plan`, `subscription`, `usage`, and effective feature/quota limits.
- Return lecture progress as a stable enum plus `progress_hint`, `failure_code`, `failure_reason`, and `summary_id`.
- Return summary relationships needed by the current UI: course, lecture number/duration/status, folder assignments, book references, deck ID, created date, and share URL.
- Return dashboard values directly rather than making the frontend calculate business metrics from unrelated lists.
- Use numeric database IDs consistently; the frontend will stop relying on current mock slugs.

## Scope boundary

No real APIs will be connected in this phase for mentors/providers, admin moderation, bookings/sessions, reviews, communities/forum, messages, calendar, Google Drive, WhatsApp summaries, blog management, or live recording. Their existing design remains available and unchanged.
