# Talimi — Backend Phase 1 Spec (Laravel 11 + MySQL 8)

Scope: public website + **student** dashboard only. Mentor/admin surfaces stay as frontend design only.
No live recording. File upload → OpenAI → summary. Checkout is a stub (no real payment gateway yet).

---

## 1. Stack & conventions

- Laravel 11, PHP 8.3, MySQL 8.
- Auth: Laravel Sanctum (SPA cookie or bearer token — bearer recommended, frontend is TanStack Start).
- API prefix: `/api/v1`. JSON only. Resources via `JsonResource`.
- Validation: FormRequest per endpoint. Errors: `422 {message, errors:{field:[...]}}`.
- Queues: `database` driver + `php artisan queue:work` (summarization runs async).
- Storage: `local`/`s3` disk, private. Audio + book files never publicly served; use signed temp URLs.
- Localization: `en`, `he`, `ar`. Store `users.locale`; return `Content-Language`.
- Timezone: store UTC, expose ISO-8601.

---

## 2. Database schema (migrations)

**users**
`id, name, email(unique), phone(nullable), password, role enum(student,mentor,admin) default student, locale enum(en,he,ar) default en, country, college_id(nullable FK), major_id(nullable FK), study_year tinyint(nullable), avatar_path, level tinyint default 1, status enum(active,suspended) default active, email_verified_at, timestamps`

**colleges** `id, name, country, timestamps`
**majors** `id, name, timestamps`
**college_major** `college_id, major_id` (pivot)

**courses** `id, user_id FK, name, color, timestamps` (student-owned)

**books** `id, user_id FK, course_id nullable FK, title, author, pages int nullable, file_path, file_size, mime, timestamps`

**lectures** (the uploaded audio unit)
`id, user_id FK, course_id FK, book_id nullable FK, title, lecture_no int, language enum(auto,en,he,ar,fr,es) default auto, use_course_context bool default true, audio_path, audio_mime, audio_size, duration_seconds nullable, status enum(uploaded,queued,transcribing,summarizing,ready,failed) default uploaded, failure_reason nullable, timestamps`

**summaries** `id, lecture_id FK unique, title, content_markdown longtext, transcript longtext nullable, language, tokens_used int nullable, model varchar, timestamps`

**folders** `id, user_id FK, name, color, timestamps`
**folder_items** `id, folder_id FK, summary_id nullable FK, text, source, timestamps`

**flashcard_decks** `id, user_id FK, course_id nullable FK, lecture_id nullable FK, name, timestamps`
**flashcards** `id, deck_id FK, front, back, source_summary_id nullable, timestamps`

**quizzes** `id, user_id FK, summary_id nullable FK, title, timestamps`
**quiz_questions** `id, quiz_id FK, question, options json, correct_index tinyint, explanation nullable`
**quiz_attempts** `id, quiz_id FK, user_id FK, score, answers json, completed_at`

**plans** `id, code enum(free,student,provider), name, price_cents, interval, features json`
**subscriptions** `id, user_id FK, plan_id FK, status enum(pending,active,canceled) default pending, started_at, ends_at, external_ref nullable`
**orders** `id, user_id FK, plan_id FK, amount_cents, currency default USD, status enum(pending,paid,failed,canceled) default pending, provider varchar nullable, provider_ref nullable, timestamps`

**usage_counters** `id, user_id FK, period char(7) /* YYYY-MM */, uploads_used int default 0, unique(user_id, period)`

Indexes: FKs, `lectures(user_id,status)`, `orders(user_id,status)`, `usage_counters(user_id,period)`.

---

## 3. Auth endpoints

| Method | Path                    | Notes                                                               |
| ------ | ----------------------- | ------------------------------------------------------------------- |
| POST   | `/auth/register`        | step-1 fields: name, email, password, role(student only in phase 1) |
| POST   | `/auth/onboarding`      | country, college_id, major_id, study_year, locale (auth required)   |
| POST   | `/auth/login`           | returns token + user                                                |
| POST   | `/auth/logout`          |                                                                     |
| GET    | `/auth/me`              | current user + plan + usage                                         |
| POST   | `/auth/forgot-password` | sends reset link                                                    |
| POST   | `/auth/reset-password`  | token, password                                                     |
| PUT    | `/profile`              | name, phone, avatar, locale, college, major, year                   |
| PUT    | `/profile/password`     | current + new                                                       |
| DELETE | `/profile`              | soft delete account                                                 |

Public reference data: `GET /colleges`, `GET /colleges/{id}/majors`, `GET /majors`.

---

## 4. Upload → summarize pipeline (core of phase 1)

**Endpoint:** `POST /api/v1/lectures` (multipart)
Fields: `audio` (mp3/wav/m4a/aac/ogg, max 500MB), `course_id` or `course_name`, `lecture_no`, `title?`, `language`, `use_course_context` bool, `book_id?`.

Flow:

1. Validate + enforce quota (`usage_counters` vs plan limit; free = 3/month). Over quota → `403 {code:"quota_exceeded"}`.
2. Store file on private disk, create `lectures` row (`status=queued`), increment counter.
3. Dispatch `ProcessLectureJob`.
4. Return `201 {lecture: {...}}` — frontend polls.

`ProcessLectureJob`:

- `status=transcribing` → OpenAI **audio transcription** (`whisper-1` or `gpt-4o-transcribe`) with `language` hint. Save `summaries.transcript`.
- `status=summarizing` → OpenAI **chat completion** with a structured prompt:
  - system: study-summary writer, output Markdown with headings, key concepts, definitions, exam tips; reply in the requested language (auto = language of transcript).
  - context: if `use_course_context`, append the last N (3) summaries of the same course, truncated; if `book_id`, append relevant book text/metadata.
- Create `summaries` row, then auto-generate a **flashcard deck** for the lecture (second call, JSON mode: `[{front,back}]`, 8–15 cards) → `flashcard_decks` + `flashcards`.
- `status=ready`. On any failure: `status=failed`, `failure_reason`, do **not** consume quota (decrement), fire `LectureFailed` notification.

Config: `OPENAI_API_KEY`, `OPENAI_SUMMARY_MODEL`, `OPENAI_TRANSCRIBE_MODEL` in `.env`. Wrap in an `OpenAiService` with retry (3×, exponential) and a 429/402 passthrough error code.

**Polling:** `GET /lectures/{id}` returns `{status, progress_hint, summary_id?}`.

---

## 5. Student REST surface

**Lectures / summaries**

- `GET /lectures` filter `course_id,status,q`, paginated
- `GET /lectures/{id}` · `DELETE /lectures/{id}`
- `GET /summaries` (list, filter by course/folder/q) · `GET /summaries/{id}`
- `PUT /summaries/{id}` (rename, edit `content_markdown` from the inline editor)
- `POST /summaries/{id}/move` (course_id / folder_id)
- `POST /summaries/{id}/share` → returns signed public link token (`share_token` column on summaries)
- `GET /summaries/{id}/pdf` → server-rendered PDF (dompdf) of the markdown
- `DELETE /summaries/{id}`

**Courses** `GET/POST/PUT/DELETE /courses`
**Books** `GET /books`, `POST /books` (pdf/epub ≤100MB), `GET /books/{id}/download` (signed), `DELETE /books/{id}`, `GET /books/{id}/summaries` (which summaries used it)
**Folders** `GET/POST/PUT/DELETE /folders`, `POST /folders/{id}/items`, `DELETE /folder-items/{id}`
**Flashcards** `GET /decks` (filter `lecture_id`), `GET /decks/{id}`, `POST /decks`, `POST /decks/{id}/cards`, `PUT/DELETE /cards/{id}`
**Quizzes** `GET /quizzes`, `POST /quizzes` (from `summary_id` or `folder_id` → AI-generated MCQs), `GET /quizzes/{id}`, `POST /quizzes/{id}/attempts`
**Dashboard** `GET /dashboard` → counts, streak (distinct active days), weekly goal progress, recent summaries, upcoming sessions (empty in phase 1).

All student routes scoped by `auth:sanctum` + policy `owned by request user`.

---

## 6. Checkout (stub)

- `GET /plans` → seeded free / student ($25/mo) / provider ($50/mo + $1/session).
- `POST /checkout` `{plan_id}` → creates `orders` row `status=pending`, returns `{order_id, checkout_url: "/checkout/{order_id}"}`.
- `POST /checkout/{order}/confirm` → marks order `paid`, activates a `subscriptions` row, raises the user's quota. **Phase-1 only**, guarded by config flag `PAYMENTS_FAKE=true` so it can be swapped for a real provider webhook later.
- Leave a `POST /api/public/webhooks/payments` route stubbed with signature-verification TODO.

---

## 7. Cross-cutting

- **Rate limits:** `throttle:60,1` global; uploads `throttle:10,1`.
- **File security:** validate real MIME (`finfo`), random storage names, never trust client filename.
- **Errors:** consistent envelope `{message, code}`; 404 for cross-tenant access (not 403).
- **Logging:** log every OpenAI call (model, tokens, duration, lecture_id) into a `ai_requests` table for cost tracking.
- **Seeders:** plans, colleges, majors, one demo student with 2 ready summaries.
- **Tests:** feature tests for register/login, upload+quota, job pipeline (OpenAI faked), summary CRUD ownership, checkout stub.
- **CORS:** allow the frontend origins; expose `Authorization`.

---

## 8. Out of scope for phase 1

Live in-browser recording, WhatsApp ingestion, Google Drive sync, mentor booking/sessions/earnings, reviews & feedback moderation, community/forum, admin dashboard, real payment provider, notifications beyond email password reset.
Keep the existing frontend screens for those untouched — they stay as static design.

---

## 9. Suggested delivery order

1. Migrations + models + seeders + auth/profile.
2. Courses, books, file storage.
3. Upload endpoint + queue + `OpenAiService` + summary generation.
4. Summaries CRUD, folders, PDF, share.
5. Auto-flashcards + quiz generation.
6. Dashboard aggregate + plans/checkout stub.
7. Tests, rate limits, cost logging.

---

## 10. Frontend contract checklist

The frontend calls the API base configured by `VITE_API_BASE_URL`. Local development defaults to `http://127.0.0.1:8000/api/v1` when the variable is unset. Production builds should set `VITE_API_BASE_URL` explicitly (for example `https://api.talimi.co/api/v1`); otherwise the client falls back to same-origin `/api/v1`. Before deploying the frontend, the Laravel API must provide:

- CORS access for the deployed frontend and local development origins, including the `Authorization` and `Content-Type` headers.
- Bearer tokens returned as `token` by register/login, with all private routes protected by Sanctum.
- Registration followed by authenticated `/auth/onboarding`; reference endpoints `/colleges` and `/majors` must be public.
- Multipart profile updates must accept `POST /profile` with `_method=PUT` because avatar uploads cannot be sent reliably as JSON PUT bodies.
- `PUT /profile` must accept `notification_preferences` (JSON). Add a nullable JSON column to `users` or a separate user preference table.
- Password reset emails must target the frontend URL `/reset-password?token=...&email=...`.
- Lecture uploads must accept the multipart keys in section 4 and return `{lecture:{id,status,progress_hint}}`; polling must return `summary_id` when ready.
- Summary responses must include `course`, `folders`, `lecture`, and `deck_id`; share must return an absolute `share_url` and PDF must return an authenticated PDF response.
- Checkout confirm must remain enabled only when `PAYMENTS_FAKE=true`; disable it before integrating a real gateway.
- Run a queue worker continuously in production. Without it, uploaded lectures remain queued and summaries are never generated.
- Confirm these routes exist before Phase 1 sign-off (they are called by the frontend but were absent from the supplied `route:list` output): `GET /books/{id}/summaries`, `POST /folders/{id}/items`, `DELETE /folder-items/{id}`, `POST /decks/{id}/cards`, `PUT /cards/{id}`, and `DELETE /cards/{id}`.
- Normalize list responses to `{data:[...]}`. During rollout the frontend also accepts named list wrappers such as `{colleges:[...]}`, `{majors:[...]}`, and `{plans:[...]}`.
- Return usage from `/auth/me` as `{uploads_used, uploads_limit, remaining}`. During rollout the frontend also accepts the legacy `{used, limit, remaining}` keys.

Server deployment also needs writable storage, `php artisan storage:link` only for public assets (never lecture/book files), migrations and seeders, a scheduler/queue process, and the OpenAI environment variables listed in section 4.
