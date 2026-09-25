# Integrations and AI review

**Project:** Talimi  
**Audit date:** 2026-09-23  
**Mode:** Audit only. No production AI, Google, or email credentials were used.

Authoritative severity after Phase 3 normalization is `audit/06-bugs-risks-deployment.md` (P0 = 0, P1 = 6).

---

## 1. Integration matrix

| Integration | Purpose | Implementation location | Configuration variables | Authentication | In/out | Persistence | Error handling | Timeout | Retries/backoff | Runtime tested? | Status | Risk | Recommended action |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| Gemini | Default transcription, summary, flashcards, quiz, Ask AI, glossary, assistant | `backend/app/Services/GeminiService.php`, `AiService` | `GEMINI_API_KEY`, `GEMINI_*_MODEL`, `GEMINI_*_FALLBACK_MODELS`, `GEMINI_FILE_POLL_*`, `SUMMARY_MODEL=gemini` | API key header | Outbound | Lecture/summary/quiz/glossary/Ask-AI rows | `AiRateLimitedException` (429/503), model fallback, 502 to client | 300s generate; 900s transcribe/upload; 60s file start; 30s poll | Job: 3 tries, 60s backoff; 429 → model fallback then 300s provider-outage delay | No (keys empty) | **NOT TESTABLE** live; implementation **PARTIAL** | Cost, 429, retired model ids | Keep keys out of repo; pin models in env; add per-user AI rate limits beyond `throttle:10,1` |
| OpenAI | Alternate driver for the same AI tasks | `backend/app/Services/OpenAiService.php` | `OPENAI_API_KEY`, `OPENAI_TRANSCRIBE_*`, `OPENAI_SUMMARY_MODEL`, `SUMMARY_MODEL=openai` | API key | Outbound | Same as Gemini | Unparseable JSON → `AiRequestFailedException` | Transcribe default 900s | Job-level only | No | **NOT TESTABLE** | 25MB transcribe cap vs Gemini Files API | Document driver switch; do not assume feature parity |
| Google OAuth (login) | Social sign-in + incremental Drive/Calendar consent | `GoogleAuthController`, Socialite | `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_REDIRECT_URI` | OAuth 2; state in Cache 10 min | Both | `users.google_*` tokens (hidden/encrypted refresh) | Invalid state → frontend error query | n/a (redirect) | None | No | **NOT TESTABLE** | State in default cache; token stored server-side (good) | Exercise on a staging client; do not log tokens |
| Google Calendar | Two-way sync of events, busy blocks, bookings | `GoogleCalendarController`, `GoogleCalendarService`, `SyncGoogleCalendarJob`, `calendar:sync` every 15 min | Same Google OAuth + `GOOGLE_CALENDAR_SYNC_BUDGET` (15s) | OAuth scopes | Both | `calendar_events`, `calendar_event_links`, `calendar_busy_blocks`, `google_calendar_synced_at` | `GoogleApiException` revoked/unavailable | Budgeted interactive sync then queue | Job comments say revoked grant is not retried blindly | Status API only (`connected: false`) | Architecture present; live **NOT TESTABLE** | Duplicate events, timezone drift, worker required | Keep schedule + worker in deploy docs |
| Google Drive | List files after extra consent | `GoogleDriveController`, `GoogleService::listFiles` | Same Google OAuth | OAuth scopes | Outbound | Scopes on user; no Drive file cache | 409 not connected; 502 on Google error | HTTP default | None beyond Google errors | Status API only | **PARTIAL** (0.5 claim is fair) | Disconnect is scope-aware (does not revoke Calendar if still needed) | Import-to-lecture path still needs a live pass |
| WebXceed / Talimi email | Transactional notification email | `EmailService`, `SendNotificationEmailJob` | `TALIMI_EMAIL_ENABLED`, `TALIMI_EMAIL_ENDPOINT`, `TALIMI_EMAIL_API_KEY`, `TALIMI_EMAIL_FROM*`, `TALIMI_EMAIL_TIMEOUT`, `TALIMI_EMAIL_QUEUE` | Shared API key in JSON body | Outbound | Notifications table always; email is best-effort | HTTP errors logged; do not fail the user action | Default 15s | Optional queue (`TALIMI_EMAIL_QUEUE`, default false) | Disabled locally | **PARTIAL** | Default API key committed in `.env.example` + `config/services.php` + a test | Rotate key; remove default; isolate PHPUnit |
| Laravel Mail (Password) | Forgot-password link | `AuthController::forgotPassword` → `Password::sendResetLink` → framework `ResetPassword` notification | `MAIL_*`, `FRONTEND_URL` | n/a | Outbound | `password_reset_tokens` | **Runtime 500**: `Route [password.reset] not defined` | Mailer-dependent | None | **Yes — failed** | **NONFUNCTIONAL** | Users cannot reset passwords | Custom notification URL using `FRONTEND_URL`; do not use named `password.reset` |
| Laravel Reverb | Private channels `user.{id}`, `conversation.{id}` | `config/reverb.php`, `src/lib/realtime.ts` | `REVERB_*`, `VITE_REVERB_*` | App key; private channel auth | Both | None (ephemeral) | Frontend Echo optional | n/a | n/a | Server process started; browser subscribe **NOT TESTABLE** | **PARTIAL** | `allowed_origins => ['*']` | Restrict origins in production |
| Lovable MCP | Editor/git sync, Vite plugin, error reporting | `vite.config.ts`, `@lovable.dev/mcp-js`, `src/lib/lovable-error-reporting.ts`, `src/lib/mcp/` | Lovable project env; root `.env` leftovers | Lovable OAuth (editor) | Outbound (errors) | None for student data | Windows path assert fails build/dev | n/a | n/a | **Yes — FAIL on Windows** | Tooling defect | Blocks local frontend on Windows | Not a production Linux/Forge defect; is a portability defect |
| Capacitor | iOS/Android WebView | `mobile/capacitor.config.ts`, `src/lib/mobile-app.ts` | Hardcoded `https://beta.talimi.co/login?talimi_app=1` | Cookie/token against production | Inbound WebView | Device WebView only | `cleartext: false` | n/a | n/a | Not built | **PARTIAL** | App cannot point at local API; store builds track beta | Separate local vs store config |
| Supabase | Leftover Lovable MCP auth helper | `src/lib/mcp/supabase.ts`, root `.env` `SUPABASE_*` | `SUPABASE_*`, `VITE_SUPABASE_*` | Supabase JWT (unused by Laravel) | Unused | Unused | n/a | n/a | n/a | Not used | **EXCLUDED FROM product path** | Confuses operators; leftover secrets risk | Remove from product env docs |
| Fake payments | Checkout + webhook stub | `PaymentService`, `CheckoutController`, `WebhookController` | `PAYMENTS_FAKE` (default **true**) | None on webhook | Inbound webhook unauthenticated | `orders` | Stub logs payload; may `confirmPayment` | n/a | n/a | Webhook POST 200 in Phase 1 | **EXCLUDED as product feature**; **P1** if the unsigned route is deployed (`AUD-P1-003`, `AUD-P1-006`) | Confirm requires a matching `provider_ref` (`fake_` + UUID) **and** fake mode | Do not expose webhook until signed; keep fake off in prod |
| jsDelivr ffmpeg.wasm | Client video → MP3 | `src/lib/video-to-audio.ts` | CDN `@ffmpeg/core@0.12.10` | None | Outbound CDN | None | `ConvertedAudioTooLargeError` at 65MB | Browser | None | Not run (UI down) | **PARTIAL** | CDN availability; WASM size; CSP | Vendor or self-host core if CSP tight |
| Google Fonts | Marketing/app fonts | `src/routes/__root.tsx` | None | None | Outbound | None | None | n/a | n/a | Static | Present | Privacy / offline | Bundle fonts if required |

No WhatsApp Business / Twilio / Meta Cloud API client exists in application PHP or `src/` (excluding `node_modules` Supabase types).

---

## 2. AI-specific review

### 2.1 Provider abstraction

`AiService` selects Gemini or OpenAI from `config('services.summary_model')` / `SUMMARY_MODEL` (default `gemini`). Contract: `AiSummaryProvider`. Prompts live **inside** `GeminiService` / `OpenAIService`, not in a separate prompt catalog.

Frontend copy and the spreadsheet still say “Lovable AI.” The student path does not call Lovable for summaries.

### 2.2 Models and limits

| Setting | Default |
|---|---|
| Gemini summary | `gemini-3.6-flash` + fallbacks `gemini-3.6-flash,gemini-3.7-flash,gemini-3.5-flash` |
| Gemini transcribe | `gemini-3.5-transcribe` + fallbacks |
| OpenAI summary | `gpt-4o-mini` |
| OpenAI transcribe | `gpt-transcribe`, 25MB max |
| Ask AI source clip | 100_000 characters |
| Ask AI question | max 2000 chars; selection max 8000 |
| Glossary default terms | 12; same 100k clip |
| Quiz | “exactly N” questions in prompt |

Model ids are env-overridable (comment notes Google retires ids and 404s).

### 2.3 Timeouts, retries, 429

- HTTP timeouts: 300s generate, 900s transcribe/upload, 30s file poll.
- `generateContentWithFallback`: on 429/503/`AiModelUnavailableException`, try the next model.
- `ProcessLectureJob`: `$tries = 3`, `$backoff = 60`, `$timeout = 1800`, provider-outage delay 300s.
- Ask AI / quiz / glossary / assistant: catch `AiRateLimitedException` → HTTP 429; other AI failures → 502.
- Interactive AI routes are `throttle:10,1` (plus global API `60,1`).

There is **no** monthly AI-spend cap distinct from lecture upload quota / 120-minute duration cap.

### 2.4 Authorization before AI

| Action | Ownership check | Notes |
|---|---|---|
| Lecture pipeline | Owner via intake | Job processes the lecture row |
| Ask AI | If `summary_id` set, must own the lecture | `summary_id` is **nullable**. A question + `selection` with no summary still calls the model. **Not an IDOR.** Cost / missing spend cap (`AUD-P2-026`) |
| Quiz generate | Summary/folder must belong to user | Tested |
| Glossary generate | Summary owned | Throttled |
| Assistant chat | Authenticated user | Not scoped to a summary; product help + study advice |

### 2.5 Persistence, duplicates, queue

- Pipeline: one summary per lecture; flashcard deck created in a transaction.
- Ask AI history: `summary_ai_questions` (limit 100 on read).
- `ProcessLectureJob` claims the lecture so two workers should not double-run (`claimLectureForProcessing`).
- Queue driver locally: `database`. Worker must be running or lectures stay queued.
- Email for “summary ready” is a second job and is suppressed when CRM is disabled.

### 2.6 HTML / markdown safety

Pipeline writes `content_html` via `MarkdownService::toHtml` then `PurifyHtmlOnSet:summary`. Frontend `summaries.$id.tsx` assigns `innerHTML` / `contentEditable` (not `dangerouslySetInnerHTML`, but the same sink). Allowlist includes `div`/`span` (see Purifier discrepancy). Public share returns `content_html` without owner PII (`PublicSummaryResource`).

### 2.7 Cost abuse

- Upload quota (`canUpload` / plan `uploads_per_month`) gates new lectures.
- Duration cap gates free-plan length (120 minutes) when duration is known.
- Unknown duration is **allowed** (`LectureIntake::assertDurationAllowed` lets `null` through).
- Ask AI without `summary_id` is only throttled 10/min.
- No token-budget per user on Ask AI / assistant.

### 2.8 Malformed responses

Gemini/OpenAI quiz parsers drop bad items; empty usable set → `AiRequestFailedException` → 502. `QuizGenerationTest` covers this with Http fakes.

### 2.9 Runtime

Live Gemini/OpenAI: **NOT TESTABLE** (empty keys; audit rule: do not spend).  
Static + PHPUnit fakes: valid evidence that the architecture exists.

---

## 3. Google integrations (extra notes)

- OAuth state: random 40 chars in Cache for 10 minutes. Stateless Socialite. Tokens stay on the server; browser gets a one-time code then Sanctum token.
- Drive `status.email` returns `$user->email` when `google_id` is set, not the Google account email. Misleading if they differ.
- `GoogleService::revoke` only hits Google’s revoke endpoint when **no** Drive/Calendar scopes remain. Spreadsheet-era fear that Drive disconnect kills Calendar is **not** true in current code.
- Calendar window is Asia/Jerusalem wall-clock days (`GoogleCalendarService::timeZone()`). Items API documents this to avoid UTC clipping.
- Scheduler: `calendar:sync` every 15 minutes, `withoutOverlapping`. Deploy must run cron/`schedule:work`.

---

## 4. Email (two stacks)

| Stack | Used for | Works locally in this audit |
|---|---|---|
| WebXceed HTTP | Notification types in `NotificationEmailTest` | Disabled by flag |
| Laravel `Password` / `ResetPassword` | Forgot password | **500** — named route `password.reset` missing |

Spreadsheet claim “Email notifications / Done / Auth emails only” is **stale**. Notification emails for forum, bookings, lectures, and mentor review are implemented. Auth reset is the broken one.

---

## 5. WhatsApp

Claimed **Not done**. Verified **MISSING**.

- `src/routes/whatsapp-summaries.tsx`: hardcoded `groups` / `summaries`, “Coming soon: live sync”.
- No backend routes, models, or env vars.
- Nav and assistant tree still link to the page.

---

## 6. Payments (out of feature scope, in risk scope)

`PAYMENTS_FAKE` defaults **true**. Checkout `checkout_url` is the confirm endpoint even in the non-fake branch. Webhook `POST /api/v1/public/webhooks/payments` is unauthenticated, unsigned, and can confirm a pending order if `payment_id` matches `orders.provider_ref`. Phase 1 POST returned 200 `{"received":true}`.

---

## 7. Lovable MCP / Windows frontend

`@lovable.dev/mcp-js` `assertContains()` compares a POSIX-style project root (`C:/...`) with `path.resolve()` (`C:\...`). `npm run dev` and `npm run build` fail on this Windows machine.

| Question | Answer |
|---|---|
| Dependency/tooling defect? | **Yes** |
| Product-code defect? | No (app routes are not the failing assert) |
| Dev-environment portability defect? | **Yes** |
| Production deployment risk? | Low if production builds on Linux/CI. High if anyone builds the SPA on Windows |

Capacitor store builds that `vite build` on a POSIX runner are unaffected.

---

## 8. Supabase leftovers

Not on the student data path. Laravel is the API. Root `.env` still carries Supabase keys from the Lovable era (values not printed). Treat as abandoned configuration.

---

## 9. Status summary for the spreadsheet integration rows

| Spreadsheet feature | Claimed | Verified |
|---|---|---|
| Lovable AI | Done | **PARTIAL** — Gemini/OpenAI, not Lovable |
| Google OAuth | Done | **NOT TESTABLE** live; architecture present |
| Google Calendar API | Done | **NOT TESTABLE** live; architecture + unit/feature tests with fakes |
| Google Drive | Partial 50% | **PARTIAL** — status/list/disconnect exist; live list not run |
| WhatsApp summaries | Not done | **MISSING** |
| Payments | Not done / excluded | **EXCLUDED FROM SCOPE**; stub is a deploy risk |
| Email notifications | Done | **PARTIAL** — CRM path implemented; reset mail **NONFUNCTIONAL**; suite not isolated |
