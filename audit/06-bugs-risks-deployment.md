# Bugs, risks, and deployment

**Project:** Talimi  
**Audit dates:** 2026-09-23 (Phase 2 evidence); Phase 3 severity normalization the same day  
**Mode:** Audit only. No remediation.

Severity follows the Phase 3 definition (see below). A red PHPUnit test is not automatically a product defect.

Phase 2 IDs are noted in parentheses where a finding was reclassified.

---

## Severity definition (authoritative)

| Priority | Use for |
|---|---|
| **P0 Critical** | Exploitable production security issue with serious impact; exposed *valid* production credentials; unauthorized financial or data mutation that is readily exploitable; data loss/corruption; system-wide authentication compromise; core system cannot safely be released *for a reason that matches the rows above* |
| **P1 High** | Important customer-facing feature completely broken; authorization weakness; serious deployment blocker; account recovery failure; important cross-user data access risk; substantial reliability/scalability problem |
| **P2 Medium** | Important defect with limited blast radius or a workaround |
| **P3 Low** | Minor defect, polish, documentation, formatting, technical debt |

---

## Phase 3 reclassification notes

| Former ID | Topic | Phase 2 | Phase 3 | Reason |
|---|---|---|---|---|
| AUD-P0-001 | Password reset 500 | P0 | **P1** (`AUD-P1-001`) | Account recovery is completely broken. That matches the P1 definition (“account recovery failure”), not confirmed credential theft or a bypass of login. |
| AUD-P0-002 | Unsigned payment webhook | P0 | **P1** (`AUD-P1-003`) | Route is public and unsigned and *can* activate a subscription, but only when `PAYMENTS_FAKE=true` **and** `payment_id` equals a stored `provider_ref` (`fake_` + UUID). Arbitrary IDs are not sufficient. Unauthorized mutation risk remains. |
| AUD-P0-003 | WebXceed API key default | P0 | **P1** (`AUD-P1-002`) | The committed value is a 32-character hexadecimal string, not an obvious placeholder. It was **not** validated against the provider. Treat as: **Potential committed credential — rotation required.** Not proven to be a live production secret. |
| AUD-P1-001 | Unauthenticated non-JSON 500 | P1 | **P2** (`AUD-P2-023`) | SPA JSON clients receive 401. Wrong status / debug leak when `Accept` is missing. Not an auth bypass. |
| AUD-P1-003 | Account delete = suspend | P1 | **P2** (`AUD-P2-024`) | Claimed delete is incomplete. Data is retained, not destroyed or exposed to others. |
| AUD-P1-004 | Admin helper vs middleware | P1 | **P2** (`AUD-P2-025`) | Current admin methods check role and returned 403 in the probe. Endpoints are not open. The gap is maintainability. |
| AUD-P1-005 | Ask AI without `summary_id` | P1 | **P2** (`AUD-P2-026`) | **Not an IDOR.** Owned summaries 404 for other users. Authenticated users can invoke general AI (cost). Throttle is `10,1`. |
| AUD-P1-006 | Frontend default production API | P1 | **P2** (`AUD-P2-027`) | Local/dev footgun. Production builds that set `VITE_API_BASE_URL` are unaffected. |
| AUD-P1-008 | Seeded mentor hidden | P1 | **P2** (`AUD-P2-028`) | Gating logic is intended and tested. Seed data omits `provider_plan_active`. |
| AUD-P1-009 | innerHTML + Purifier `div`/`span` | P1 | **P2** (`AUD-P2-029`) | XSS **was not demonstrated**. This is a broad allowlist and an HTML sink, plus a spec/test mismatch. |
| AUD-P1-010 | Two email stacks | P1 | **P2** (`AUD-P2-030`) | Architecture inconsistency. The user-visible break is password reset (`AUD-P1-001`). |
| AUD-P1-012 | APP_DEBUG exception paths | P1 | **P2** (`AUD-P2-031`) | Local debug disclosure. Production risk only if `APP_DEBUG` is left true. |
| AUD-P1-013 | Live Google/AI/CRM not proven | P1 | Removed from defect register | Audit limitation, not a product defect. See final report § limitations. |

No finding remains P0 under the tightened definition.

---

## Consolidated register

| ID | Priority | Area | Finding | Evidence | Impact | Recommended fix |
|---|---|---|---|---|---|---|
| AUD-P1-001 | P1 | Auth | Forgot-password returns 500; recovery is nonfunctional | `POST /api/v1/auth/forgot-password` (audit probe). `AuthController::forgotPassword` → `Password::sendResetLink`. Framework `ResetPassword` notification calls `route('password.reset')`. No named route exists. | Users cannot reset a forgotten password. The feature is claimed Done. | Send a link to `{FRONTEND_URL}/reset-password?token=…&email=…`. Do not depend on a Breeze web route. |
| AUD-P1-002 | P1 | Secrets | Potential committed email API credential | Non-empty default in `backend/.env.example`, `config/services.php` `talimi_email.api_key`, and `NotificationEmailTest`. 32-character hexadecimal string; not `changeme` / empty. **Not validated** against WebXceed. | If that default is still accepted by the CRM, repository clones can send mail as Talimi. | **Potential committed credential — rotation required.** Remove defaults; use a test-only key in PHPUnit. |
| AUD-P1-003 | P1 | Payments | Public unsigned webhook can confirm fake-mode orders | `POST /api/v1/public/webhooks/payments` is **outside** `auth:sanctum` (`backend/routes/api.php`). `WebhookController::payments` has no signature check. Phase 1 POST returned 200 `received`. `handlePaymentCompleted` loads `Order` by `payment_id` = `provider_ref`. `PaymentService::confirmPayment` writes `paid` and creates a subscription **only when** `PAYMENTS_FAKE` is true (default **true**). Refs are `fake_` + UUID. | Payments are out of *feature* scope. The route is still deployable. A caller who knows a pending `provider_ref` can grant a plan in fake mode. Guessing a UUID is not practical. | Disable the route until a provider exists; require HMAC; default `PAYMENTS_FAKE` false in production. |
| AUD-P1-004 | P1 | Courses & Books | Book `course_id` is not owner-scoped | `StoreBookRequest`: `course_id` => `nullable\|exists:courses,id`. `BookController::store` writes the id. | User A can attach a book to user B’s course (metadata integrity). The file remains owner-scoped. | Scope `exists` to `courses.user_id` of the authenticated user. |
| AUD-P1-005 | P1 | Infrastructure | Lecture job timeout 1800s must match the worker | `ProcessLectureJob::$timeout = 1800`. Spreadsheet claims worker timeout 1800. This audit’s worker used 30s. Forge command was not inspected. | A short worker kills transcription mid-job. | Deploy `queue:work --timeout=1800` (or higher) and document it. |
| AUD-P1-006 | P1 | Payments | `PAYMENTS_FAKE` defaults true | `config/services.php` `payments.fake` => `env('PAYMENTS_FAKE', true)`. Checkout URL is the confirm endpoint in both branches. | A production deploy that omits the variable grants plans without a payment provider. | Default false when `APP_ENV=production`; refuse checkout if no provider is configured. |
| AUD-P2-001 | P2 | Tests | PHPUnit inherits `TALIMI_EMAIL_ENABLED` | `phpunit.xml` omits the flag. 21 failures with local false. | CI is red for an environment reason. | Set the flag and a fake key in `phpunit.xml`. |
| AUD-P2-002 | P2 | Content | Purifier test / SPEC vs live allowlist | Test forbids `<div`/`<span`; `config/purify.php` `summary` allows them. SPEC is narrower. | Intended sanitizer contract is unclear. Not a demonstrated XSS. | Align SPEC, config, and test. |
| AUD-P2-003 | P2 | Performance | Student list endpoints are unbounded | Summaries, courses, books, decks, quizzes, glossary, sessions, full message history use `get()`. | Large accounts will hit memory/payload limits. | Paginate; cap message history. |
| AUD-P2-004 | P2 | Realtime | Reverb `allowed_origins` is `*` | `config/reverb.php` | Any origin may attempt a websocket connect. | Restrict to Talimi hosts. |
| AUD-P2-005 | P2 | App shell | Language switcher hidden on small screens | `AppShell`: `hidden sm:inline-flex` | Mobile / Capacitor users cannot change language from the shell. | Show the switcher in the mobile menu. |
| AUD-P2-006 | P2 | Community | Group pages use hardcoded groups and in-memory reports | `community-data.ts` `addReport` (process memory). Forum API is separate. | Group “reports” never reach admins. | Remove or wire groups to the forum API. |
| AUD-P2-007 | P2 | Integrations | WhatsApp page is design-only | Hardcoded arrays; “Coming soon”. No backend. | Matches claimed Not Done. Navigation still promotes it. | Hide the nav item until an API exists. |
| AUD-P2-008 | P2 | Mobile | Capacitor always loads beta | `mobile/capacitor.config.ts` `https://beta.talimi.co/login?talimi_app=1` | Store builds track beta, not a local bundle. | Separate local / beta / production flavors. |
| AUD-P2-009 | P2 | Docs | Laravel 11 / MySQL vs Laravel 13 / SQLite | Docs vs `composer.lock` 13.26.1 and `.env.example` sqlite. Root README is a Lovable brief. | Operators follow the wrong stack. | Rewrite setup docs. |
| AUD-P2-010 | P2 | Auth | Access token in `localStorage` | `src/lib/api.ts` / `auth.tsx` | XSS would steal the session. Standard SPA tradeoff. | Accept, or move to httpOnly cookies if stateful Sanctum is complete. |
| AUD-P2-011 | P2 | Drive | Status email is the Talimi user email | `GoogleDriveController::status` | UI can show the wrong Google account. | Store the Google profile email. |
| AUD-P2-012 | P2 | Messages | Any user can start a conversation with any `user_id` | `MessageController::store` | Unexpected DMs / spam. Not file IDOR. | Restrict to booking participants or listed mentors. |
| AUD-P2-013 | P2 | AI | Interactive AI is synchronous HTTP | Ask / quiz / glossary / assistant | Proxy timeouts on slow providers. | Align proxy timeouts; queue heavy generation. |
| AUD-P2-014 | P2 | Uploads | ffmpeg.wasm loaded from jsDelivr | `src/lib/video-to-audio.ts` | CDN / CSP / first-use size. | Self-host `@ffmpeg/core`. |
| AUD-P2-015 | P2 | Recordings | Unknown duration skips the 120-minute *per-lecture* cap | `LectureIntake::assertDurationAllowed` allows `null` | Client can omit duration if the probe fails. | Reject or require a probe on the free plan. |
| AUD-P2-016 | P2 | i18n | Mentor badge and some strings are English-only | `Forum.tsx` `"Mentor"`; `__root.tsx` 404/error | Incomplete EN/AR/HE. | Move copy into dictionaries. |
| AUD-P2-017 | P2 | Frontend | `ErrorComponent` types `error` as `Error` | `tsc` TS2322 `src/routes/__root.tsx:120` | Typecheck fails; non-Error throws may break the boundary. | Use `ErrorComponentProps` / `unknown`. |
| AUD-P2-018 | P2 | Config | Supabase leftovers | `src/lib/mcp/supabase.ts`, root `.env` keys | Operators may think Supabase is the product API. | Remove from product env docs. |
| AUD-P2-019 | P2 | Admin | Duplicate “Processing” nav entries | `AppShell` admin nav | Confusing chrome. | Deduplicate. |
| AUD-P2-020 | P2 | Mentors | Provider payout step is a disabled placeholder | `signup.tsx` step 6 | Application still submits. Payouts wait on payments (excluded). | Leave disabled; do not claim payouts. |
| AUD-P2-021 | P2 | Frontend | Lovable MCP rejects `C:/` vs `C:\` | `npm run dev` / `build` fail on Windows | This machine cannot UI-test. Linux/CI builds should work. | Tooling fix or skip the plugin on Windows. |
| AUD-P2-022 | P2 | Calendar | Live Google two-way sync not exercised | Keys empty; `calendar/status` `connected: false` | Claimed Done cannot be live-confirmed. PHP fakes exist. | Staging connect. |
| AUD-P2-023 | P2 | Auth / API | Unauthenticated non-JSON requests 500 | `GET /api/v1/dashboard` without `Accept: application/json` → 500 `Route [login] not defined`. JSON Accept → 401. | Wrong contract; path disclosure if `APP_DEBUG=true`. SPA is unaffected. | Return JSON 401 for all `/api/*` guests. |
| AUD-P2-024 | P2 | Auth | “Delete account” only suspends | `ProfileController::destroy` | Tokens cleared; rows and files remain. Claimed delete is not met. | Purge or rename the action to deactivate. |
| AUD-P2-025 | P2 | Admin | Admin authorization is a controller helper, not route middleware | `AdminController::authorizeAdmin` and copies. Routes share `auth:sanctum`. Student `GET /admin/stats` → 403 in the probe. | Current endpoints are protected. A future method that omits the helper would be reachable. | `role:admin` middleware on `/admin/*`. |
| AUD-P2-026 | P2 | AI | Ask AI can run without a summary (cost, not IDOR) | `AskAiController::ask`: `summary_id` nullable. If set, query is `whereHas lecture.user_id = auth`. Probe IDOR on summaries returned 404. Throttle `10,1`. | **A (cross-user summary): not found.** **B (general AI): yes.** **C (cost): yes, 10 calls/minute, no spend cap.** | Require an owned source if product policy demands it; add a usage budget. |
| AUD-P2-027 | P2 | Deploy | Frontend default API is production | `src/lib/api.ts` fallback `https://api.talimi.co/api/v1` | Local UI can hit production if env is unset. | Fail closed without `VITE_API_BASE_URL`. |
| AUD-P2-028 | P2 | Mentors | Demo seed omits `provider_plan_active` | `MentorSeeder` approves and lists; flag stays false. `MentorProfile::scopePubliclyVisible` requires the flag. `GET /mentors` → total 0. Availability 403 `PROVIDER_PLAN_INACTIVE`. `ProviderEntitlementTest` 15 passed. | **Product rule is correct.** Demo marketplace looks empty. | Seed the flag for the demo mentor, or document the admin step. |
| AUD-P2-029 | P2 | XSS | Summary editor assigns `innerHTML`; Purifier allows `div`/`span` | `summaries.$id.tsx`; `config/purify.php` `summary`. No executable payload was demonstrated. | Hardening item and spec mismatch (`AUD-P2-002`). Not a confirmed XSS. | Keep purify-on-set; tighten allowlist to the agreed spec. |
| AUD-P2-030 | P2 | Email | Two outbound mail stacks | `EmailService` (CRM HTTP) vs Laravel `Password` notification | Operators who disable CRM still hit Laravel mail on reset (and that path 500s). | One outbound path for all mail. |
| AUD-P2-031 | P2 | API | Debug JSON includes exception class and file | Student 403 `ADMIN_STATS` included `exception` and `file` while `APP_DEBUG` was true | Acceptable locally. Unsafe if debug is left on in production. | `APP_DEBUG=false` in production. |
| AUD-P2-032 | P2 | Recordings | Free-plan “monthly 120 minutes” is not implemented | Requirement: monthly cap. Code: per-lecture max 120 + 3 uploads/month. No `SUM(duration_seconds)` for the period. | A free user can upload 3 × 119 minutes in one month. | Implement a monthly minute ledger, or change the written requirement. |
| AUD-P3-001 | P3 | Lint | ~3316 Prettier errors | `npm run lint` | Formatting only. | `npm run format` once. |
| AUD-P3-002 | P3 | Frontend | Several `exhaustive-deps` disables | Listed in `05` | Possible stale closures. | Review each disable. |
| AUD-P3-003 | P3 | Tests | Pipeline test expects `content_html` null | `ProcessLectureJob` writes HTML | Red test; product moved on. | Update the test. |
| AUD-P3-004 | P3 | Tests | Flashcard PUT test expects 422 | `UpsertFlashcardRequest` uses `sometimes` on PUT | Red test; partial updates are intended. | Update the test or the contract. |
| AUD-P3-005 | P3 | Performance | Dashboard is chatty | Multiple counts per request | Fine at demo scale. | Revisit with volume. |
| AUD-P3-006 | P3 | Dead code | `calendar-data.ts` unused by calendar page | Calendar uses `calendarApi` | Confusion. | Delete unused dummy modules. |
| AUD-P3-007 | P3 | Docs | Spreadsheet stale “Not done” rows | Cap, ffmpeg, refresh, reports, dashboard stats, provider gating exist | Planning drift. | Refresh the sheet from the matrix. |
| AUD-P3-008 | P3 | Sharing | Public share is summaries only | `POST /summaries/{id}/share` | “Sharing tokens” overstates if it meant all study tools. | Clarify product scope. |

---

## Priority counts (authoritative)

| Priority | Count |
|---|---|
| P0 | **0** |
| P1 | **6** |
| P2 | **33** |
| P3 | **8** |
| **Total** | **47** |

(47 = 46 Phase 2 items after one limitation was removed from the register, plus `AUD-P2-032` for the monthly-minute gap.)

---

## Topic notes

### Password reset — still a release issue

Recovery is **nonfunctional**. Classification is P1 because the P1 definition names account-recovery failure. Users who forget a password cannot recover the account through the documented API.

### Payment webhook — in scope as security, out of scope as a product feature

| Question | Answer |
|---|---|
| Public route? | Yes. `POST /api/v1/public/webhooks/payments` is not in the Sanctum group. |
| Authentication / signature? | None. |
| What can it mutate? | A *pending* order whose `provider_ref` equals `payment_id`, and only if `PAYMENTS_FAKE=true`: status `paid` + new `subscriptions` row. If fake is false, `confirmPayment` returns false and does not write. |
| Likely reachable if the API is deployed? | Yes. The route is registered. |
| Is an arbitrary `payment_id` enough? | No. It must match a stored ref (`fake_` + UUID). |

### Ask AI

| Question | Answer |
|---|---|
| A. Access another user’s summary? | **No.** `summary_id` is loaded with `whereHas('lecture', user_id = auth)`. Other IDs 404. |
| B. Invoke general AI without a summary? | **Yes**, if `question` + `selection` are sent. |
| C. Uncontrolled cost? | **Partially.** Authenticated `throttle:10,1` plus global `60,1`. No monthly token/spend cap. |
| IDOR? | **Do not describe as IDOR.** |

### Admin authorization (current protection)

Admin actions are **not** open. Protection is:

1. `auth:sanctum` on the shared API group  
2. A **controller** `authorizeAdmin()` / `abort_unless($request->user()?->role === 'admin')` on each admin method reviewed  
3. No `role:admin` **route middleware**  
4. No admin policy class on those controllers  

Student tokens received 403 on `/admin/stats` and `/admin/users`.

### Mentor provider gating

- **Product rule:** listed + approved + `provider_plan_active` (`ProviderAccess`, `MentorProfile::scopePubliclyVisible`). Tests: 15 passed. **Intended.**  
- **Seed:** approved and listed, flag false. **Demo data inconsistency** (`AUD-P2-028`).

### HTML Purifier

- Proven exploitable XSS: **not demonstrated**  
- Specification mismatch: **yes** (SPEC/test vs `div`/`span` allowlist)  
- Broad allowed HTML: **yes** (`div`, `span`, `a[href]`) plus a frontend `innerHTML` sink  

---

## Deployment checklist (observe only)

1. `APP_DEBUG=false`, `APP_ENV=production`  
2. `PAYMENTS_FAKE=false`; webhook disabled or signed  
3. Rotate the WebXceed key; no defaults in git  
4. `TALIMI_EMAIL_ENABLED` explicit  
5. Queue worker timeout ≥ 1800  
6. Cron: `calendar:sync`, `lectures:prune-uploads`  
7. Reverb process + restricted origins  
8. `FRONTEND_URL` and Google redirect URIs match the live SPA  
9. `VITE_API_BASE_URL` baked into the frontend build  
10. Private disk + signed URLs  
11. Documented production database with backups  
12. Do not rely on a Windows workstation to build the SPA until the MCP path check is fixed  
