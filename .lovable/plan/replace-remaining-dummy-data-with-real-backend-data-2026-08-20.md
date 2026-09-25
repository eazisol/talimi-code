# Replace remaining dummy data with real backend data

## What is still dummy today

**Admin panel (all static arrays in `src/lib/admin.ts` + `src/lib/feedback-data.ts`)**

- Users, Admins, Mentors lists
- Orders, Summaries list + detail, Blog articles
- Platform reviews, Session feedbacks
- Admin dashboard KPIs

**Mentor side**

- Earnings page: transactions table and monthly chart are hardcoded (`src/lib/mentor-data.ts`)
- Mentor profile page reviews are hardcoded
- Sessions, students and messages are already live

**Marketing pages**

- Pricing plans and comparison table (inline array)
- Blog featured post, posts, categories (inline arrays)
- Community page highlights use the static `MENTORS` array

**Student side**

- Levels/perks (`LEVELS` in `src/lib/student.ts`) used by the profile page
- Folders shown on the summaries index use the static `FOLDERS` array (folders API exists)
- `Books`/`Folder` sample constants left over in `src/lib/student.ts`
- Review tags on `review.$id` are a fixed list
- Calendar demo data (`src/lib/calendar-data.ts`) still present although calendar is live
- Mentor list falls back to the static `MENTORS` array when the API fails

**Already real:** auth, dashboard, summaries, books, quizzes, flashcards/SRS, glossary, Ask AI, forum, mentor discovery/availability, bookings, sessions, messaging, Google auth + Drive, checkout plans.

## Work plan

### 1. Admin panel (largest chunk)

Backend (`backend/`): add admin-scoped endpoints under `/api/v1/admin/*` guarded by an `admin` role check —
`users`, `admins`, `mentors`, `orders`, `summaries` (+ show), `reviews`, `feedbacks`, `blog` posts (CRUD), and a `stats` endpoint for dashboard KPIs. Each returns the standard `{ data, meta }` envelope with pagination, search and status filters.
Frontend: add `src/lib/admin-api.ts` and rewire `admin.users`, `admin.list`, `admin.mentors`, `admin.orders`, `admin.summaries.*`, `admin.reviews`, `admin.feedbacks`, `admin.blog`, `admin.index` to fetch with loading/empty/error states. Keep `PeopleAdmin` as the shared table component, feeding it API rows.

### 2. Mentor earnings

Backend: `GET /api/v1/mentor/earnings` (transactions derived from completed sessions, with gross/fee/net and status) and `GET /api/v1/mentor/earnings/summary` (balance, pending, this month, lifetime, last-6-month series). Optional `POST /mentor/payouts` stub for the Withdraw button.
Frontend: wire `mentor.earnings.tsx` to those endpoints; wire mentor profile reviews to the existing reviews endpoint. Delete `MENTOR_EARNINGS`/`MENTOR_MONTHLY`/`MENTOR_REVIEWS`.

### 3. Marketing pages

Backend: `GET /api/v1/plans` already exists — extend it with feature lists so pricing renders from it. Add `GET /api/v1/blog/posts` and `GET /api/v1/blog/posts/{slug}` (public, admin-managed by step 1).
Frontend: pricing and blog pages fetch from the API with static content only as an SSR-safe skeleton; community highlights use the live mentors endpoint.

### 4. Student misc

Backend: expose student level/perks on `/auth/me` (or a `GET /levels` catalog) so the profile page reflects real progress.
Frontend: summaries index uses the live folders API instead of `FOLDERS`; profile page reads level from the API; remove the static-mentor fallback in `mentor-api.ts` in favour of an explicit error state; delete `calendar-data.ts`, `mentors.ts` sample data, and unused constants in `student.ts`.

## Technical notes

- All new endpoints follow the existing Laravel patterns: FormRequest validation, API Resources, policies for ownership, and role middleware for `/admin/*`.
- Frontend fetches go through the existing `src/lib/api.ts` helpers (`ApiError`, `toList`, `errorMessage`) with the same loading/error UI conventions used by `dashboard.tsx` and `books.tsx`.
- Static modules are deleted only after every consumer is migrated so nothing breaks mid-way.
- Requires running new migrations (blog posts, payouts) and `php artisan route:clear` after deploy.
