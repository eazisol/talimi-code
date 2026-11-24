# Talimi — Backend Phase 1 Spec (Laravel 11 + MySQL 8)

## 1. Stack & Conventions
- Laravel 11, PHP 8.3+, MySQL 8
- Auth: Laravel Sanctum (bearer token)
- API prefix: /api/v1, JSON only
- Validation: FormRequest per endpoint
- Queues: database driver
- Storage: local disk, private
- Localization: en, he, ar

## 2. Database Schema

### users
id, name, email(unique), phone(nullable), password, role enum(student,mentor,admin) default student, locale enum(en,he,ar) default en, country, college_id(nullable FK), major_id(nullable FK), study_year tinyint(nullable), avatar_path, level tinyint default 1, status enum(active,suspended) default active, email_verified_at, timestamps

### colleges
id, name, country, timestamps

### majors
id, name, timestamps

### college_major (pivot)
college_id, major_id

### courses
id, user_id FK, name, color, timestamps

### books
id, user_id FK, course_id nullable FK, title, author, pages int nullable, file_path, file_size, mime, timestamps

### lectures
id, user_id FK, course_id FK, book_id nullable FK, title, lecture_no int, language enum(auto,en,he,ar,fr,es) default auto, use_course_context bool default true, audio_path, audio_mime, audio_size, duration_seconds nullable, status enum(uploaded,queued,transcribing,summarizing,ready,failed) default uploaded, failure_reason nullable, timestamps

### summaries
id, lecture_id FK unique, title, content_markdown longtext, content_html longtext nullable, transcript longtext nullable, language, tokens_used int nullable, model varchar, timestamps

content_html holds the rich-text body the summary editor works on. The AI pipeline (ProcessLectureJob) seeds it with the summary's content_markdown rendered to HTML by MarkdownService (CommonMark GFM, raw HTML stripped, unsafe links disabled); the editor then overwrites it on save. Summaries created any other way may leave it null. Every write, from the pipeline or the editor, is sanitized by the Summary model's PurifyHtmlOnSet cast against the `summary` allowlist in config/purify.php:
- Elements: p, br, h1-h4, strong, b, em, i, u, mark, ul, ol, li, blockquote, code, pre, a, div, span, sub, sup, hr, del, table, thead, tbody, tfoot, tr, th, td (tables and sub/sup were added so AI summaries keep their tables and chemistry notation). Anything else (img, iframe, object, form, script, style, font, h5/h6, ...) is removed and its text kept, or for script/style dropped with its contents.
- div and span are allowed because the browser contentEditable editor emits a `<div>` per line on Enter (removing it would merge lines) and the editor sets per-block direction for Arabic/Urdu (RTL) text.
- Attributes: `dir` (only `ltr` or `rtl`) and `style` on p, h1-h4, ul, ol, li, blockquote, pre, div and span; `href` on a, limited to http, https and mailto. All other attributes, including on* event handlers, class, id and target, are removed.
- `style` may only contain `text-align` (left, right, center, justify) and `direction` (ltr, rtl). Every other CSS property is removed.
Reads return content_html alongside content_markdown so clients can fall back to rendering markdown when it is null.

Flashcards: POST /api/v1/decks/{id}/cards requires both front and back. PUT /api/v1/cards/{id} is a partial update: it must send at least one of front/back, a side that is sent must be a non-blank string of at most 2000 characters, and a side that is left out keeps its stored value.

### glossary_terms
id, user_id FK, summary_id nullable FK, term, definition, source enum-ish (manual|ai), timestamps

### folders
id, user_id FK, name, color, timestamps

### folder_items
id, folder_id FK, summary_id nullable FK, text, source, timestamps

### flashcard_decks
id, user_id FK, course_id nullable FK, lecture_id nullable FK, name, timestamps

### flashcards
id, deck_id FK, front, back, source_summary_id nullable, timestamps

### quizzes
id, user_id FK, summary_id nullable FK, folder_id nullable FK, title, status enum-ish string default ready (processing|ready|failed), timestamps

### quiz_questions
id, quiz_id FK, question, options json, correct_index tinyint, explanation nullable, position (no timestamps)

### quiz_attempts
id, quiz_id FK, user_id FK, score (number correct), total_questions (count at submit time), answers json, completed_at

### plans
id, code enum(free,student,provider), name, price_cents, interval, features json

### subscriptions
id, user_id FK, plan_id FK, status enum(pending,active,canceled) default pending, started_at, ends_at, external_ref nullable

### orders
id, user_id FK, plan_id FK, amount_cents, currency default USD, status enum(pending,paid,failed,canceled) default pending, provider varchar nullable, provider_ref nullable, timestamps

### usage_counters
id, user_id FK, period char(7) (YYYY-MM), uploads_used int default 0, unique(user_id, period)

### ai_requests (for cost tracking)
id, lecture_id FK nullable, model, tokens_used int, duration_ms int, created_at

## 3. Auth Endpoints
- POST /api/v1/auth/register - name, email, password, optional phone, locale, role(student|mentor)
- POST /api/v1/auth/onboarding - country, college_id, major_id, study_year, locale
- POST /api/v1/auth/login - returns token + user
- POST /api/v1/auth/logout
- GET /api/v1/auth/me - current user + plan + usage
- POST /api/v1/auth/forgot-password
- POST /api/v1/auth/reset-password
- PUT /api/v1/profile
- PUT /api/v1/profile/password
- DELETE /api/v1/profile
- GET /api/v1/colleges
- GET /api/v1/colleges/{id}/majors
- GET /api/v1/majors

## 4. Upload → Summarize Pipeline

POST /api/v1/lectures (multipart):
- audio (mp3/wav/m4a/aac/ogg, max 500MB)
- course_id or course_name
- lecture_no
- title (optional)
- language
- use_course_context bool
- book_id (optional)

Flow:
1. Validate + enforce quota (free = 3/month)
2. Store file on private disk, create lectures row (status=queued)
3. Dispatch ProcessLectureJob
4. Return 201 {lecture}

ProcessLectureJob:
- status=transcribing → Gemini native audio transcription. Audio is uploaded through the
  Gemini Files API (uploads run to 500 MB, well past the 100 MB inline limit), polled until
  it reports ACTIVE, referenced by file_uri in generateContent, then deleted.
- status=summarizing → Gemini generateContent with structured prompt
- Create summaries row + auto-generate flashcard deck (8-15 cards, constrained by a
  responseSchema so the model returns parseable JSON)
- status=ready or failed

GET /api/v1/lectures/{id} returns {status, progress_hint, summary_id}

## 5. Student REST Surface
- GET/POST/PUT/DELETE /api/v1/courses
- GET /api/v1/books, POST /api/v1/books, GET /api/v1/books/{id}/download (signed), DELETE /api/v1/books/{id}
- GET /api/v1/lectures, GET /api/v1/lectures/{id}, DELETE /api/v1/lectures/{id}
- GET /api/v1/summaries, GET /api/v1/summaries/{id}, PUT /api/v1/summaries/{id}, DELETE /api/v1/summaries/{id}
- POST /api/v1/summaries/{id}/move (course_id/folder_id)
- POST /api/v1/summaries/{id}/share → returns share_token
- GET /api/v1/summaries/{id}/pdf → dompdf
- GET/POST/PUT/DELETE /api/v1/folders
- GET /api/v1/folders/{id}/items, POST /api/v1/folders/{id}/items, DELETE /api/v1/folder-items/{id}
- GET/POST/PUT/DELETE /api/v1/decks
- GET /api/v1/quizzes, POST /api/v1/quizzes (throttle:10,1), GET /api/v1/quizzes/{id}
- POST /api/v1/quizzes/{id}/attempts

Quiz generation:
- POST /api/v1/quizzes takes summary_id or folder_id (at least one, ownership enforced in
  validation so a foreign id is a 422 on that field), plus optional title and question_count
  (3-20, default 8). Passing a `questions` array skips generation and imports them verbatim.
- Source text is the summary's content_markdown, or a folder's items (linked summary content
  when present, otherwise the item text) capped at 100k characters.
- Gemini is called with a responseSchema, and structurally invalid questions (no options, a
  correct_index outside the options) are dropped. If nothing usable survives, no quiz row is
  written.
- 201 returns the quiz with questions nested inside it:
  {"quiz": {id, title, status, summary_id, folder_id, questions: [{id, question, options,
  correct_index, explanation}]}}. GET /quizzes/{id} returns the same shape. GET /quizzes omits
  the question bodies and reports questions_count / attempts_count instead.
- Errors: 422 {message, errors} for validation, 422 {message, code: EMPTY_SOURCE} when the
  source has no text, 429 {message, code: AI_RATE_LIMITED}, 502 {message, code:
  AI_GENERATION_FAILED}, 404 for another user's quiz.
- Attempts return {score, total, percentage} where score is the number correct. Answers are
  matched to questions by position.
- GET /api/v1/glossary (filters: summary_id, q), POST /api/v1/glossary, PUT /api/v1/glossary/{id}, DELETE /api/v1/glossary/{id}
- POST /api/v1/glossary/generate {summary_id, count?} (throttle:10,1) → AI-extracted terms, deduped per summary
- POST /api/v1/ask {question, summary_id?, selection?} (throttle:10,1) → {answer}
- GET /api/v1/dashboard

## 6. Checkout Stub
- GET /api/v1/plans
- POST /api/v1/checkout {plan_id}
- POST /api/v1/checkout/{order}/confirm
- POST /api/v1/public/webhooks/payments (stub)

## 7. Config
.env needs:
- GEMINI_API_KEY (from https://aistudio.google.com/apikey)
- GEMINI_SUMMARY_MODEL=gemini-3.6-flash
- GEMINI_SUMMARY_FALLBACK_MODELS=gemini-3.6-flash,gemini-3.7-flash,gemini-3.5-flash
- GEMINI_TRANSCRIBE_MODEL=gemini-3.5-transcribe
- GEMINI_TRANSCRIBE_FALLBACK_MODELS=gemini-3.5-transcribe,gemini-3.6-flash,gemini-3.7-flash,gemini-3.5-flash
- PAYMENTS_FAKE=true
- DB_QUEUE_RETRY_AFTER=2000 (must exceed ProcessLectureJob's 1800s timeout)

## 8. Implementation Steps

Create all files in ~/Sites/talimi following Laravel 11 conventions:

1. Migrations in database/migrations/
2. Models in app/Models/
3. Controllers in app/Http/Controllers/Api/V1/
4. FormRequests in app/Http/Requests/
5. Resources in app/Http/Resources/
6. Jobs in app/Jobs/
7. Services in app/Services/
8. Policies in app/Policies/
9. Seeders in database/seeders/
10. Routes in routes/api.php
11. Update bootstrap/app.php for API prefix and CORS

Key requirements:
- Sanctum auth on all /api/v1/* except /auth/register, /auth/login, /auth/forgot-password, /auth/reset-password, /colleges, /colleges/{id}/majors, /majors, /plans, /public/*
- All student routes scoped by auth + policy ownership
- Consistent error format: {message, code}
- Rate limits: throttle:60,1 global; uploads throttle:10,1
- File security: validate MIME with finfo, random storage names
- Log all OpenAI calls to ai_requests table
- Seed plans, colleges, majors, demo student with 2 summaries
- Queue worker: php artisan queue:work

Make sure to create the SPEC.md file at ~/Sites/talimi/SPEC.md with this content.
## 9. Phase 2 — Sprint 1: Mentor Marketplace

Tables: `mentor_profiles` (one per mentor user, unique `slug`, pricing in cents, `verification_status`
pending|approved|rejected, `certificate_path`, `is_listed`, `rating_avg`/`rating_count`),
`mentor_availability` (weekly rules: weekday 0-6, start/end time, slot_minutes),
`mentor_availability_exceptions` (per-date blocks, optionally a time range).

Public endpoints:
- GET /api/v1/mentors — filters: q, field, university, degree, max_price, min_rating, sort
  (rating|price|newest), paginated. Only approved + listed mentors.
- GET /api/v1/mentors/filters — distinct fields / universities / degrees.
- GET /api/v1/mentors/{slug}
- GET /api/v1/mentors/{slug}/slots?days=14 — bookable slots generated from the weekly rules in the
  mentor's timezone, minus exceptions and past times.

Mentor (auth, role mentor|admin; the profile row is created on first read):
- GET/PUT /api/v1/mentor/profile — bio, profession, field, university, degree, languages, tags,
  chat_price, zoom_price, timezone, is_listed (listing requires an approved certificate).
- POST /api/v1/mentor/profile/certificate — multipart pdf/jpg/png ≤10MB; resets status to pending.
- GET /api/v1/mentor/availability, PUT /api/v1/mentor/availability {rules:[...]} (full replace)
- POST /api/v1/mentor/availability/exceptions, DELETE /api/v1/mentor/availability/exceptions/{id}

Admin (auth, role admin):
- GET /api/v1/admin/mentors?status=pending — verification queue with counts
- POST /api/v1/admin/mentors/{id}/approve
- POST /api/v1/admin/mentors/{id}/reject {reason}
- GET /api/v1/admin/mentors/{id}/certificate — downloads the uploaded certificate

Run `php artisan migrate` to create the three tables.
