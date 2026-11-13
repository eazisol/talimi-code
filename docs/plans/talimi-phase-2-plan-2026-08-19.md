# Talimi — Phase 2 Plan

Phase 1 delivered the student summary pipeline (upload → transcribe → summarize → study tools), the forum, and mock-driven mentor/admin dashboards. Phase 2 turns the remaining mock surfaces into real product: **mentoring as a paid, bookable, reviewable service**, plus real payments, messaging and notifications.

## Workstream 1 — Mentor marketplace (real data)

Today `/mentors`, mentor profiles and the mentor dashboard read from `src/lib/mentors.ts` and `src/lib/mentor-data.ts`.

- Mentor profile records: bio, profession, field, university, degree, languages, tags, hourly/chat pricing, certificate verification status.
- Mentor availability: weekly recurring rules + date exceptions; slot generation respects timezone.
- Public mentor list with server-side filters (major, university, degree, price, rating) and pagination.
- Admin verification queue: approve/reject the certificate uploaded at signup; only approved mentors appear publicly.
- Frontend: swap the mocks for API calls, keep the current UI.

## Workstream 2 — Booking & sessions

- Booking creates a real session (chat or Zoom) against a held slot; double-booking is rejected server-side.
- Session lifecycle: pending → accepted/declined → completed / cancelled / no-show, with mentor accept/decline from `/mentor/sessions`.
- Student `/sessions` and `/calendar` read real sessions; ICS feed for the calendar.
- Zoom (or Meet) link generated per session and attached to both dashboards.
- Post-session review flow: `/review/$id` writes a real review, feeds mentor rating and `/admin/reviews` moderation.

## Workstream 3 — Payments & wallet

- Real checkout for the three plans (Free, Student $25/mo, Provider $50/mo + $1/session) replacing the `PAYMENTS_FAKE` stub.
- Per-session charges: hold on booking, capture on completion, refund on mentor cancellation.
- Subscription state gates quotas (upload limits, AI question generation, mentor booking).
- Mentor earnings: real ledger behind `/mentor/earnings`, payout requests, platform commission.
- `/admin/orders` shows real orders, refunds and payouts.

## Workstream 4 — Messaging & notifications

- Persistent 1-on-1 chat between student and mentor tied to a session (`/messages`, `/mentor/messages`), with attachments and read receipts.
- Live updates (polling first, websockets if the host supports it).
- Notification center + email notifications: booking requested/accepted, session reminder, summary ready, review request, forum reply.
- Per-user notification preferences already stored on the user record get honored.

## Workstream 5 — Study depth

- Spaced repetition for flashcards (SM-2): due counts on the dashboard's "what to review today" widget.
- Quiz history and progress analytics per course.
- Summary versioning + collaborative sharing beyond the current share token.
- Real Google Drive OAuth for `/drive` (currently static) and real WhatsApp intake for `/whatsapp-summaries`.

## Workstream 6 — Platform & admin

- Blog/CMS behind `/admin/blog` publishing to the public `/blog`.
- Analytics dashboard for admins: signups, uploads, AI cost per user (the `ai_requests` table already tracks this), revenue.
- Full i18n coverage (EN/HE/AR) across the app shell, not just marketing, including RTL layout QA.
- Automated visual QA pack from the Phase 1 plan wired to run per release.

## Suggested sequencing

```text
Sprint 1  Mentor profiles + availability + admin verification (WS1)
Sprint 2  Booking, sessions lifecycle, reviews (WS2)
Sprint 3  Payments, subscriptions, earnings ledger (WS3)
Sprint 4  Messaging + notifications (WS4)
Sprint 5  Study depth + admin/platform polish (WS5, WS6)
```

## Technical notes

- Backend stays Laravel 11 + MySQL under `backend/`, same `/api/v1` conventions, Sanctum auth, FormRequests, Resources, policies per model.
- New tables: `mentor_profiles`, `mentor_availability`, `mentor_availability_exceptions`, `sessions`, `session_messages`, `reviews`, `payouts`, `wallet_transactions`, `notifications`, `flashcard_reviews`, `posts` (blog).
- Payments through a real provider (Stripe recommended) with a signed webhook at `/api/v1/public/webhooks/payments`; the stub endpoint already exists.
- Frontend keeps `src/lib/student-api.ts` style typed clients; add `mentor-api.ts` and `admin-api.ts` and delete the mock modules as each screen is migrated.

## Open questions

- Payment provider and which entity collects funds / handles mentor payouts.
- Video provider: Zoom API, Google Meet, or an embedded WebRTC room.
- Whether mentor pricing is set by mentors or fixed by the platform.
