# What's still missing

Audit of the current codebase. Groups/communities are excluded per your earlier decision.

## 1. Payments and checkout (biggest gap)

Checkout confirms a fake order: the page literally says no external payment was charged, and there is no payment provider wired anywhere in the app or the API. Missing:

- Real provider (Stripe or Paddle) with checkout session creation.
- Order created and marked paid from the provider webhook (the webhook route exists but is not tied to a provider).
- Plan/subscription entitlement so paid features actually unlock.
- Mentor payouts from the earnings data that already exists.

## 2. Pages still on hardcoded data

- Admin > Feedbacks: whole page reads a static `SESSION_FEEDBACKS` array. Needs a session-feedback endpoint plus list/filter/moderate actions.
- Community > Students tab: static student list. Needs a public student directory endpoint (opt-in, safe fields only).
- WhatsApp summaries page: static groups and summaries lists.
- Student levels/perks on the profile page: static level ladder, not driven by real activity/XP.
- Mentors list falls back to a bundled sample list before the API responds, so stale sample mentors can flash on screen.

## 3. Feature gaps

- Notifications: no real notification feed or unread state anywhere.
- Global search in the app shell is not backed by a search endpoint.
- Mentor settings weekday/pricing config is partially local, not fully persisted.

## 4. Ops / release readiness

- No automated test suite for the frontend or the Laravel API.
- No end-to-end QA pass on the deployed beta domain since the last batch of features.
- Backend deploy checklist (migrations + `route:clear`) is still manual.

## Suggested order

1. Payments end-to-end (checkout -> order -> webhook -> entitlement).
2. Admin feedbacks + student directory on live data.
3. Notifications and global search.
4. WhatsApp summaries and student levels on live data.
5. QA pass and video walkthrough of the full flow.

## Technical notes

- Frontend: TanStack Start, data through React Query clients in `src/lib/*-api.ts`; the offending pages import arrays from `src/lib/feedback-data.ts`, `src/lib/mentors.ts`, `src/lib/student.ts`.
- Backend: Laravel in `backend/`, ~140 routes in `routes/api.php`; new work means controller + resource + route + migration, then `php artisan migrate && php artisan route:clear`.
- Payments would add an orders/subscriptions state machine plus a signature-verified webhook handler replacing the current placeholder.

Tell me which item to start with and I'll write a build plan for it.
