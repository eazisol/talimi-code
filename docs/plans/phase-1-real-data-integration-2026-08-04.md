# Phase 1 real-data integration

## Goal

Make every Phase 1 student screen display and modify the authenticated student's Laravel/MySQL data. Keep mentor, admin, community, booking, Google Drive, WhatsApp, and other out-of-scope screens as existing design-only pages.

## Confirmed current gaps

- `/profile` renders a hardcoded demo student instead of the authenticated user.
- `/dashboard` renders hardcoded name, summaries, courses, streak, goals, counts, tasks, and subscription usage even though a dashboard API client already exists.
- `/books`, `/folders`, and `/study` still use local sample arrays rather than their existing Phase 1 API endpoints.
- `/record` uploads and polls real lectures, but still falls back to sample courses/books and uses a hardcoded quota.
- `/summaries` uses live list data, but folder filtering and some actions are incomplete.
- `/summaries/:id` loads the title/body/course from the API, while metadata, key points, folders, and study links still use demo values.
- Profile editing initializes before `/auth/me` may finish loading, so fields can remain blank even after the user arrives.

## Implementation

### 1. Stabilize authentication and API response handling

- Normalize `/auth/login`, `/auth/register`, and `/auth/me` responses so both Laravel Resource envelopes and direct JSON shapes resolve consistently.
- Keep the authenticated user, plan, subscription, and usage in one shared auth state.
- Add explicit unauthenticated and API-error states instead of silently showing examples.
- Rehydrate profile forms when authenticated user data arrives; keep email read-only unless the backend supports email changes.

### 2. Connect profile and settings

- Replace the demo profile object with `/auth/me` data: name, email, phone, country, college, major, study year, avatar, locale, level, plan, subscription, and usage.
- Populate profile statistics from the dashboard response rather than fixed values.
- Make edit-profile save, password change, notification preferences, avatar upload, and account deletion refresh shared auth data after success.
- Show clear loading, empty, validation, and failed-request states.

### 3. Connect the student dashboard

- Load `/dashboard` and `/auth/me` for the greeting, streak, weekly goal, counts, recent summaries, courses, plan, and upload quota.
- Link recent summaries using their real IDs.
- Keep upcoming sessions empty in Phase 1, as specified, while preserving the existing visual section.
- Remove or label any dashboard widgets that have no Phase 1 backend source rather than presenting fake student activity.

### 4. Complete upload and summary workflows

- Load only real courses, books, and quota on `/record`; remove sample fallbacks and keep live recording disabled.
- Create courses through `POST /courses`, then select the returned course.
- Preserve multipart lecture upload, processing polling, failure reasons, quota refresh, and redirect to the generated summary.
- Complete summary list filters and folder/course movement with real IDs and selectors.
- Populate summary detail metadata from its lecture/course/folder/deck response, and direct Flashcards to the returned `deck_id`.
- Replace local highlight-folder changes with `POST /folders/{id}/items`; use API folders throughout.

### 5. Connect books, folders, flashcards, and quizzes

- `/books`: list, upload the actual PDF/EPUB file, delete, download/view, and load “used by summaries” from the API.
- `/folders`: list, create, update, delete, add items, and remove items through the API.
- `/study`: load decks/cards and quizzes from the API; open real decks/quizzes, add cards, generate quizzes from real summaries/folders, and submit attempts.
- Preserve existing layouts and interactions while replacing only their data source and mutation logic.

### 6. Verify checkout and account recovery

- Keep plans and fake checkout connected to `/plans`, `/checkout`, and `/checkout/{id}/confirm`.
- Refresh auth/plan state after confirmation.
- Verify forgot/reset password requests and surface Laravel validation errors consistently.

## Laravel backend work required

Confirm or add these `/api/v1` endpoints and response fields:

- Auth/profile: `/auth/register`, `/auth/onboarding`, `/auth/login`, `/auth/logout`, `/auth/me`, `/profile`, `/profile/password`, forgot/reset password.
- Student data: `/dashboard`, CRUD `/courses`, CRUD `/folders`, folder-item add/delete, books upload/list/delete/download/summaries, lecture upload/status, summary list/detail/update/move/share/PDF/delete, decks/cards, quizzes/attempts, plans/checkout.
- `/auth/me` must return `user`, `plan`, `subscription`, and `usage`; user relations should include college and major objects plus an absolute avatar URL.
- `/dashboard` must return streak, week days, weekly goal, counts, recent summaries, and courses using the contract in the backend specification.
- Summary detail must include `course`, `folders`, `lecture`, `book`, and `deck_id`.
- All protected records must be scoped to the Sanctum-authenticated user.
- Run migrations, seed plans/reference data, configure CORS for the frontend origins, set the OpenAI environment variables, and keep a queue worker running.

## Validation

- Test register → onboarding → dashboard with a new student.
- Test logout/login and confirm the same profile and records reload from MySQL.
- Test profile/avatar/settings updates and page refresh persistence.
- Test course creation, file upload, queue processing, generated summary, PDF/share, auto-generated flashcards, and quiz attempt.
- Test books/folders CRUD, checkout confirmation, validation errors, expired tokens, empty accounts, and API downtime.
- Verify no Phase 1 screen displays Reem/demo biology data for a real authenticated account.
