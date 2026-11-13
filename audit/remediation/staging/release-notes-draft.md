# Release notes (DRAFT) - Talimi batches 1-5

Draft for owner review, 2026-11-10. Sources: `development-verification-2026-11-05.md`, `...-batch2-...`, `...-batch3-...`, `...-batch4-2026-11-06.md`, `infra-hardening-batch2-2026-11-05.md`, `feature-status-2026-11-06.csv`, and the batch 5 agent reports. Items from other batch-5 agents (A to E, G) are NOT described here until their reports are merged: add them before publishing. Live providers (Gemini, OpenAI, Google, CRM email, payments) were never exercised for real; see `acceptance-scenarios.md`.

## For users (student, mentor, admin)

- **Password reset works.** The forgot-password flow sends a one-time link to the app's reset page; expired or used links are refused and unknown emails get the same neutral answer.
- **Books can only be attached to your own courses.** Adding a book to somebody else's course is refused.
- **Summaries.** New courses and folders appear in the Summaries filter right away; right-to-left (Arabic/Hebrew) summaries and mixed-direction blocks display correctly; phone layout no longer overflows.
- **Uploads.** Warnings before leaving the page or logging out while a recording uploads; chunked uploads, cancel and retry; clearer failure reasons when processing times out ("Processing took too long and was stopped. You can retry this lecture.").
- **Books** have a language (with a free-text "Other") and appear in My Books immediately.
- **Community.** Posts, replies, reactions, reporting and the moderation queue work end to end; the Mentor badge shows only for approved mentors; group reports reach moderators.
- **Mentors and sessions.** Time slots follow each mentor's timezone including daylight-saving changes; a cancelled or declined slot can be booked again; invalid session status changes are refused; reviews and ratings stay consistent after moderation; earnings count only valid sessions; the mentor settings page and certificate view for admins now work.
- **Calendar** shows Sunday to Saturday weeks in the Jerusalem timezone and can sync with Google Calendar once connected (needs live verification).
- **Language switcher** is available in the phone menu (English, Arabic, Hebrew).
- **Google connection** shows the actual Google account email.
- **Messages** load in pages and keep correct order.
- **Account protection:** repeated wrong passwords for one email are temporarily blocked (10 per minute).
- **Profile.** Saving the profile no longer fails for new accounts (it rejected every user with no country), the bio is saved, an uploaded avatar is shown, and changing the password signs out your other sessions. Student verification shows its status and can be resubmitted.
- **Sign-up.** Choosing a college before the list has loaded can no longer leave you with a half-created account.
- **Failed recordings** now explain the reason in your language (timeout, provider blocked, provider unavailable, invalid file, quota) instead of showing raw provider text. "Download as PDF" on a summary now downloads a real PDF.
- **Sharing.** Shared summaries open on a public Talimi page (`/share/...`) that works without signing in; the owner can revoke the link (API only for now).
- **Courses.** Deleting a course keeps its lectures and summaries (they become unassigned), as the screen promises.
- **Books.** Drag and drop upload, signed downloads, a clear message for files over 100 MB.
- **Mentors.** Availability editor shows and removes blocked days and is translated; booking dialog works on phones and resets the time when you change day; mentors can cancel an upcoming session; public mentor profiles show reviews; timezones are validated.
- **Admin.** Dashboard shows real numbers (storage used, AI provider configured yes/no) instead of placeholders; the student-verification queue, problem-report triage and community statistics now show real data; blog posts are sanitised and have public article pages; college/major delete and create no longer error.
- **Google.** Sign-in with Google now requires a verified Google email before linking to an existing account. Drive lists files in pages and survives expired tokens.
- **Phones.** "New course", "Upload book" and "New folder" are reachable on phones.

## Technical / operations

Backend (Laravel 13, PHP 8.3)
- Security: payment webhook is OFF unless `PAYMENTS_WEBHOOK_SECRET` is set (HMAC required); fake payments can never be on in production; committed email key default removed (rotation still required); admin routes behind an `admin` middleware; JSON 401 for every unauthenticated `/api/*` request; CORS is environment driven (no localhost in production, `*` ignored with credentials).
- Batch 5 infrastructure: baseline API security headers (`X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer`, HSTS on HTTPS); per email+IP login throttle; student list endpoints capped at `API_LIST_MAX_ITEMS` (default 2000) with optional `?limit=&offset=` (AUD-P2-003, backward compatible); `db:seed` in production no longer creates demo accounts or a default-password admin (`ADMIN_SEED_PASSWORD` required).
- Queue: `retry_after` 2000 (> the 1800 s lecture job timeout), `failOnTimeout` so timed-out lectures fail cleanly and are retryable; Reverb origins configurable via `REVERB_ALLOWED_ORIGINS`.
- Scheduler: `calendar:sync` every 15 min, `lectures:prune-uploads` hourly (needs the cron entry).
- AI: provider base URLs, timeouts and model fallbacks configurable; interactive AI has its own throttle; cost/policy flags exist but are OFF by default.

- Batch 5 (feature agents): Google sign-in links accounts only when `email_verified` is true (an unverified claim can no longer take over an account); Drive queries are escaped and Google errors map to 409/422/429/503 (never 502); calendar jobs retry with backoff and have `failed()` handlers, and concurrent jobs cannot create duplicate Google events; blog content is stripped of markup on write; summary saves are capped by `SUMMARY_MAX_CONTENT_CHARS` (default 200000); lecture failures expose a stable `failure_code`; a public share endpoint `GET /public/shared/{token}` (60/min) and owner `DELETE /summaries/{id}/share`; `GET /mentors/{slug}/reviews` (public); named rate limiters for login/register/forgot/reset/password-change/verification/support reports; `MESSAGING_POLL_TIMEOUT` (default 20; use 1 only on a single-threaded dev server).
- Batch 5 migrations (additive): `2026_11_10_140000_add_bio_to_users_table`; `2026_11_10_160000_lectures_course_set_null_on_delete` (lectures survive course deletion; its `down()` is intentionally a no-op).

Database migrations (additive, nullable): `add_language_to_books`, `add_slot_lock_to_mentor_sessions` (swaps the unique index; now re-runnable and its `down()` restores the old index when possible), `add_target_ref_to_forum_reports`, `add_google_email_to_users`. MySQL behaviour UNVERIFIED.

Frontend: no production API fallback (`VITE_API_BASE_URL` or same-origin), `tsc` and `eslint` clean, `vite build` passes, EN/AR/HE dictionaries for new student screens (native-speaker review pending).

Test status at the end of batch 5: **779 backend tests passing**; Playwright **472 passed, 0 failed, 1 deliberate skip** across 45 spec files on a disposable database with local stubs (no live provider); `tsc` and `eslint` clean (11 known warnings); `vite build` passes.

## Known limitations / client decisions
- Access token stays in `localStorage` (SPA tradeoff); account "delete" still deactivates; free-plan monthly minutes and Ask-AI budget/policy flags are OFF pending decisions; who may start a chat; WhatsApp and payments/payouts are out of phase 1.
- Mobile app still loads the beta site; release flavor proposed, not applied.
- Password-reset email needs a real mail transport; CRM key must be rotated.
