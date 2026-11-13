# Phase 1 API completion and contract alignment

## Confirmed findings

The Laravel backend already exposes the main Phase 1 routes for authentication, onboarding, profile, dashboard, courses, uploads, summaries, decks, quizzes, plans, and checkout.

The frontend currently calls these routes that are absent from the supplied Laravel route list:

- `GET /api/v1/books/{id}/summaries`
- `POST /api/v1/folders/{id}/items`
- `DELETE /api/v1/folder-items/{id}`
- `POST /api/v1/decks/{id}/cards`

The Phase 1 specification also expects card editing/removal, but the supplied route list has neither:

- `PUT /api/v1/cards/{id}`
- `DELETE /api/v1/cards/{id}`

Two deployed public API payloads do not match the frontend contract:

- `/colleges`, `/majors`, and `/plans` return named wrappers such as `{ "colleges": [...] }`, while the frontend only normalizes arrays or `{ "data": [...] }`.
- The observed `/auth/me` payload returns usage as `{ used, limit, remaining }`, while the frontend reads `{ uploads_used, uploads_limit }`.

The current `/study` screen still displays static flashcards, quizzes, glossary entries, summary choices, and folder choices even though most deck/quiz APIs exist.

## Implementation plan

### 1. Complete the missing Laravel routes

- Add the book-summary relationship endpoint, scoped to the authenticated owner.
- Add folder-item creation and deletion with ownership policies and validation.
- Add flashcard creation, editing, and deletion endpoints scoped through the owning deck.
- Return `404` rather than exposing another user's resources.
- Add feature tests for successful operations, validation failures, and cross-user access.

### 2. Standardize API response contracts

Prefer consistent Laravel resource envelopes:

- Lists: `{ "data": [...] }`, with pagination metadata when applicable.
- Single resources: `{ "data": {...} }` or consistently documented top-level resources.
- `/auth/me`: `{ user, plan, subscription, usage: { uploads_used, uploads_limit, remaining } }`.
- Lecture upload: `{ lecture: { id, status, progress_hint } }`.
- Book download: `{ download_url: "absolute signed URL" }`.
- Summary share: `{ share_url: "absolute URL" }`.

Keep a small defensive frontend normalizer for named wrappers during deployment so existing responses do not blank the signup and pricing screens.

### 3. Connect the Study screen to real data

- Load decks and their cards from `/decks` and `/decks/{id}`.
- Create flashcards through `/decks/{id}/cards` and persist edits/deletions.
- Load quizzes from `/quizzes`, open `/quizzes/{id}`, generate from real summary/folder IDs, and submit attempts.
- Replace static summary/folder selectors with `/summaries` and `/folders` data.
- Keep glossary and “Ask AI” visibly unavailable or static until dedicated backend endpoints are intentionally added; they are not required by the current Phase 1 route contract.

### 4. Verify the end-to-end Phase 1 flows

Test with an authenticated student:

1. Register, onboard, log in, reload, and load the real profile.
2. Edit profile, notifications, and password.
3. Create a course and upload a lecture file.
4. Run the queue worker until the lecture becomes ready and opens its summary.
5. Rename, edit, move, share, download, and delete a summary.
6. Create folders/items and upload/view/download/delete books.
7. Open the generated deck, add/edit/delete cards, create a quiz, and submit an attempt.
8. Verify dashboard counts/quota and checkout stub behavior.

## Backend deployment checklist

- Run migrations, including Sanctum and all Phase 1 tables.
- Keep `php artisan queue:work` running under a process manager.
- Configure OpenAI variables and private file storage.
- Allow CORS for the preview, published site, and localhost, including `Authorization` and `Content-Type`.
- Keep public routes outside `auth:sanctum`: register, login, forgot/reset password, colleges, majors, and plans.
- Protect all student data routes with Sanctum plus ownership policies.
- Run Laravel feature tests before deployment, then clear route/config caches.

## Not required for Phase 1

Mentor/admin operations, community, booking, messaging, WhatsApp, Google Drive, live recording, real payment processing, glossary generation, and summary “Ask AI” can remain as existing frontend designs.
