# Code quality, security, performance, maintainability

**Project:** Talimi  
**Audit date:** 2026-09-23  
**Mode:** Audit only. Frontend could not boot on this Windows machine; backend API and PHPUnit were used.

Authoritative severity after Phase 3 normalization is `audit/06-bugs-risks-deployment.md` (P0 = 0, P1 = 6). Some inline priorities below remain as originally written; prefer `06` if they differ.

---

## 1. Frontend static quality

### 1.1 TypeScript

`npx tsc --noEmit` **FAIL** — one error:

```
src/routes/__root.tsx(120,3): error TS2322
ErrorComponent props `{ error: Error }` is not assignable to `ErrorComponentProps`
(`error` is `unknown`).
```

**Cause:** TanStack Router types `errorComponent` as `ErrorComponentProps` where `error: unknown`. The local function is declared:

```
function ErrorComponent({ error, reset }: { error: Error; reset: () => void })
```

Line 120 passes that function to `createRootRouteWithContext`. `console.error(error)` and `reportLovableError(error, ...)` then assume an `Error` instance.

**Impact:** Production `vite build` is already blocked on Windows by Lovable MCP. On a POSIX builder, `tsc` is not in the `build` script, so this may not fail CI unless typecheck is added. At runtime a thrown non-`Error` value (string, object) can break the root error UI or Lovable reporting. Severity: **P2** (type-safety / error-boundary robustness), not a user-facing feature hole by itself.

No `@ts-ignore` / `@ts-expect-error` in `src/` except generated `routeTree.gen.ts` (`eslint-disable`). Search for `: any` / `as any` in `src/` returned **no matches**.

### 1.2 ESLint

`npm run lint` → **3336 problems (3316 errors, 20 warnings)** (Phase 1).

| Class | Approximate share | Severity for this audit |
|---|---|---|
| `prettier/prettier` | ~3316 errors | Formatting only. **Do not inflate.** |
| `react-hooks/exhaustive-deps` | several files disable the rule (`summaries.$id.tsx`, `signup.tsx`, `sessions.tsx`, mentor pages, `ReviewSession.tsx`, `AssistantBot.tsx`) | Real stale-closure risk; **P3** unless a specific bug is proven |
| `react-refresh/only-export-components` | warnings | Dev HMR. **P3** |

There is no frontend test runner. Quality signal is lint + tsc + code reading only.

### 1.3 API errors, queries, forms

- Transport: `src/lib/api.ts` — 401 clears `localStorage` token; `ApiError` carries status/code/errors/`retryAfter`.
- React Query is used on community, calendar, drive, blog, admin, assistant. Student dashboard, courses, books, summaries use `useEffect` + `useState` plus `useStudentDataRefresh`.
- Invalidation is ad hoc (`announceStudentDataChange`). Spreadsheet “cache not invalidated” for new courses in Summaries is **stale** — `summaries.index.tsx` refreshes on `courses`/`folders`/`summaries`/`books`.
- Loading/empty states exist on dashboard, search, mentors, forum. Not runtime-verified in a browser.
- Route guards: `AppShell` session check, not TanStack `beforeLoad`. Direct URL shows a sign-in card rather than a hard redirect.
- Forms: mix of controlled inputs and `react-hook-form`/`zod` on some UI kit forms. Signup is large and multi-step.

### 1.4 Localization

EN / AR / HE dictionaries are typed (`AppDict = typeof en`; marketing files comment that a missing key is a compile error). Hardcoded English remains:

- `Forum.tsx` Mentor badge text `"Mentor"`
- Forum dialog placeholders
- `ErrorComponent` / 404 copy in `__root.tsx`
- Some signup placeholders (`+972…`, names)
- Language switcher is `hidden sm:inline-flex` in `AppShell` — **absent on narrow viewports** (claimed “language selector polish / Partial 50%” still fair)

### 1.5 Accessibility / XSS-sensitive rendering

- Language switcher has `aria-label="Change language"`.
- Summary editor uses `contentEditable` + `innerHTML` assignment (`summaries.$id.tsx`). That is an XSS sink. Backend Purifier is the control. Allowlist includes `div`/`span` (test expected them removed).
- Only `dangerouslySetInnerHTML` in `src/` is `components/ui/chart.tsx` (Recharts style injection), not user HTML.
- Mobile summary: `contentEditable={!nativeMobileApp}` — native app is read-only, which is safer.

### 1.6 Upload handling (frontend)

- Chunked uploader in `upload-manager.ts`; `beforeunload` when a transfer is active.
- `AppShell.requestSignOut` confirms if `hasActiveTransfer()`.
- Video path: `video-to-audio.ts` loads ffmpeg.wasm from jsDelivr, 65MB output cap, 48kbps mono MP3. Not executed (UI down).

---

## 2. Security review

### 2.1 Authentication

| Topic | Finding | Priority |
|---|---|---|
| Sanctum bearer | Token in `localStorage` (`talimi.auth.token`). XSS ⇒ session theft. Standard SPA tradeoff. | P2 |
| Logout | Current token deleted; probe `ME_AFTER_LOGOUT` = 401 | — |
| Password change | Checks `current_password`; revokes other tokens | — |
| Password reset | `Password::sendResetLink` throws **500** `Route [password.reset] not defined`. Reset POST exists but users never receive a working link. | **P1** (`AUD-P1-001`) |
| OAuth state | 40-char random, Cache 10 minutes, pulled once | — |
| Session leakage | Tokens not in cookies for the SPA path; Capacitor uses production site | P2 |
| Account deletion | `ProfileController::destroy` deletes avatar + tokens, sets `status=suspended`. Data (summaries, lectures, files) **remain**. Login then 403 `ACCOUNT_SUSPENDED`. Claimed “delete account” is **suspension**. | P2 (`AUD-P2-024`) |
| Unauthenticated JSON | `Accept: application/json` → 401 | — |
| Unauthenticated non-JSON | Missing/generic Accept → **500** `Route [login] not defined` + exception path. `bootstrap/app.php` renders JSON for `api/*` but Sanctum still redirects to a named `login` route that does not exist. | P2 (`AUD-P2-023`) |

### 2.2 Authorization / IDOR

Probe registered a second user and requested demo-owned IDs:

| Resource | Result |
|---|---|
| `GET /summaries/1` | 404 (scoped query) |
| `GET /courses/1` | 404 |
| `GET /decks/1` | 404 |
| `GET /admin/stats` as student | 403 |

Policies exist for Course, Book, Lecture, Summary, Folder, FlashcardDeck, Quiz. Many controllers use `$request->user()->relation()->findOrFail($id)` instead of policies.

**Open issue — books `course_id`:** `StoreBookRequest` validates `course_id` as `nullable|exists:courses,id` with **no ownership check**. `BookController::store` writes that id. User A can attach a book to user B’s course. Cross-user listing still scopes books by owner, so this is metadata IDOR / integrity, not file theft. **P1**.

**Forum:** delete allowed for author or admin. Reports create `ForumReport` rows. Community **group** pages (`communities.$id.tsx`) call in-memory `addReport()` — **not** the API. Dual reporting stacks.

**Mentors / sessions / messages:** `MessageController::store` accepts `user_id` and will `firstOrCreate` a conversation with that user. Any authenticated user can open a thread to any other user id. **P2** (spam / harassment), not classic IDOR of private files.

**Calendar:** items filtered by `mentor_id` / `student_id` / `user_id`.

**Admin:** `authorizeAdmin()` / `abort_unless(role === 'admin')` **inside controllers**. Routes live in the same authenticated group as student routes. Forgetting the helper on a new method exposes it. Probe confirmed student 403 on `/admin/stats` and `/admin/users`. Impersonation: cannot nest, cannot target admins, 60-minute token, `not-impersonating` on checkout. `ImpersonationTest` 21 passed.

**Signed book file:** `GET` named `books.file` + `signed` middleware. Handler uses `Book::findOrFail($id)` without user check — correct **if and only if** the signature is unforgeable. Leak of a 30-minute URL shares the file.

### 2.3 Upload security

| Control | Evidence |
|---|---|
| Lecture MIME / size | `LECTURE_MAX_UPLOAD_SIZE` default 150MB; chunk 5MB; TTL 24h; `lectures:prune-uploads` hourly |
| Books | `mimes:pdf,epub`, max 102400 KB |
| Certificates / student proof | pdf/jpg/jpeg/png (webp for students), 10MB |
| Storage | `private` / `local` disks under `storage/app` |
| Path traversal | `store()` / `storeBookFile` — not user-supplied paths |
| Chunk ownership | upload session tied to user (see `ChunkedLectureUploadTest`) |
| Executables | Not an image-pipeline; books limited to pdf/epub |

FFmpeg CLI is optional for duration; unknown duration **bypasses** the 120-minute cap.

### 2.4 XSS / content safety

- AI HTML purified with `summary` config (allows `div`/`span`/`a[href]`).
- `iframe`/`img` stripped in the failing test’s leftover assertions that *did* pass.
- `CSS.AllowedProperties` = `text-align,direction` only.
- Forum body is stored as text; no Purifier on forum in the files reviewed. If the UI ever renders HTML, that is a separate XSS path. Current Forum UI treats body as text.
- Public shared summaries expose purified HTML.

### 2.5 API security

| Topic | Finding |
|---|---|
| Rate limit | Global `throttleApi('60,1')`; AI/upload-ish routes `10,1`; support reports `10,1` |
| CORS | Explicit talimi + Lovable + localhost:8080/3000 + `capacitor://localhost`. `supports_credentials: true`. No `localhost:5173` |
| Validation | Form requests on a subset of endpoints; others inline `validate()` |
| Mass assignment | User `$fillable` does **not** include `provider_plan_active` (admin sets it explicitly). Good |
| Serialization | User `hidden`: password, remember_token, google tokens. Public summary omits email/lecture_id |
| Verbose errors | APP_DEBUG local: 403/404 JSON include `exception` and file path (probe `ADMIN_STATS` 403). Production must set `APP_DEBUG=false` |
| Admin route protection | Convention, not middleware |
| Impersonation | Tested; checkout blocked |

### 2.6 Secrets / configuration

**Do not print values.** Types and locations only:

| Type | Location |
|---|---|
| Default WebXceed email API key (non-empty default) | `backend/.env.example`, `backend/config/services.php` default, `NotificationEmailTest` assertion |
| Production-oriented frontend API default | `src/lib/api.ts` fallback `https://api.talimi.co/api/v1` |
| Capacitor production URL | `mobile/capacitor.config.ts` → `https://beta.talimi.co` |
| Supabase leftovers | Root `.env` (`SUPABASE_*` / `VITE_SUPABASE_*`) — treat as leftover credentials |
| Local `APP_KEY` | `backend/.env` (generated this audit; gitignored) |
| Empty AI/Google keys | `backend/.env` / `.env.example` |

No other hardcoded production tokens were copied into this report. The email default key is a **committed secret-shaped value** and should be rotated.

---

## 3. Performance and scalability

Each finding: evidence, current behavior, risk, expected, action, priority.

### 3.1 Unbounded list endpoints

**Evidence:** `SummaryController::index`, `CourseController`, `BookController`, `FlashcardDeckController`, `QuizController`, `GlossaryController`, `LectureController`, `SessionController`, `MessageController::index` and `show` (all messages), `MentorEarningsController::summary` (`MentorSession::where(...)->get()`), `BlogController` admin list, `AdminForumController` threads/reports.

**Current:** Full collection for the user (or all blog posts).

**Risk:** Response size and memory grow linearly with lectures/messages. Earnings summary loads every session for aggregates.

**Expected:** Cursor/offset pagination on student libraries and messages; SQL aggregates for earnings.

**Action:** Paginate summaries/decks/messages; cap earnings queries. **P2**

### 3.2 Dashboard aggregation

**Evidence:** `DashboardController` — several counts (`Flashcard` whereHas, lectures whereHas summary, quizzes, courses withCount, recent summaries with `lecture.course`, weekly activity, due flashcards, upcoming sessions).

**Current:** Multiple queries per dashboard load; not a single N+1 loop, but chatty.

**Risk:** Acceptable at demo scale; will slow as flashcards grow (`whereHas` due count).

**Expected:** Cached counters or indexed `due_at` query.

**Action:** Add composite indexes if missing; consider summarizing in `study_activities`. **P3**

### 3.3 N+1 / eager load

**Evidence:** Forum index eager-loads user + reaction counts (good). Search runs many separate `->get()` queries (summaries, courses, folders, highlights, books, …) each limited internally.

**Risk:** Search is bounded per type; still several queries per keystroke if the UI debounces poorly.

**Action:** Confirm frontend debounce; keep per-type limits. **P3**

### 3.4 Synchronous AI / long jobs

**Evidence:** Ask AI, glossary generate, quiz generate, assistant chat run **in the HTTP request**. Lecture pipeline is queued (`timeout` 1800).

**Risk:** Gateway 502 on slow Gemini; PHP/nginx timeouts. Interactive 300s HTTP timeout is longer than most proxies.

**Expected:** Short HTTP timeout + 429/502; or queue Ask AI.

**Action:** Align proxy timeouts; keep lecture work on the worker. **P1** for deploy config, **P2** for product.

### 3.5 Uploads / video

**Evidence:** Chunked 5MB parts; client ffmpeg.wasm ~30MB core from CDN; 65MB MP3 cap.

**Risk:** Browser memory on long videos; CDN failure; no server-side video transcode.

**Expected:** Fail clearly; keep chunks on disk; prune abandoned uploads (scheduled hourly).

**Action:** Keep prune cron; monitor wasm failures. **P2**

### 3.6 Queue / failed jobs

**Evidence:** `DB_QUEUE_RETRY_AFTER=2000` in example; job tries=3 backoff=60; `QueueHealth` starved-seconds=120. Failed jobs table exists (Laravel default).

**Risk:** If worker is down, lectures stay `queued`. UI polls lecture status.

**Expected:** Worker + timeout 1800 in production (spreadsheet claim).

**Action:** Verify Forge worker command matches job timeout. **P1** (ops)

### 3.7 External API timeouts

Gemini 300/900s; email 15s; calendar interactive budget 15s then queue.

**Risk:** Email default 15s is fine. Gemini 900s requires worker timeout ≥ 1800.

**P2**

### 3.8 Realtime / polling

Messages: long-poll ~20s plus optional Reverb. Calendar: 15-minute sync. Dashboard does not poll.

**Risk:** Long-poll ties PHP workers. Reverb `allowed_origins=['*']`.

**Action:** Prefer websocket in production; restrict Reverb origins. **P2**

### 3.9 Indexes

Not exhaustively dumped. Ownership columns (`user_id`, `lecture_id`, `due_at`) are used heavily. Confirm migrations have indexes on `flashcards.due_at`, `lectures.user_id+status`, `conversation_messages(conversation_id, created_at)`. **P3** until measured.

---

## 4. Maintainability

| Topic | Assessment |
|---|---|
| Boundaries | Split SPA + Laravel API is clear. Lovable/Supabase leftovers blur docs |
| Coupling | Frontend modules per domain (`student-api`, `mentor-api`, `forum-api`). Manual DTO types, no OpenAPI |
| Duplicated logic | Admin `authorizeAdmin` copied per controller; duration/quota in `LectureIntake` (good). Community reports exist twice (API vs `community-data.ts`) |
| Services | AI, email, Google, lecture intake, provider access, notifications — real service layer |
| Controllers | `AdminController` is large (~560 lines). `GeminiService` is very large |
| Validation | Mixed FormRequest / inline |
| Components | Radix/shadcn kit; student screens are often one-file pages |
| Config consistency | Docs Laravel 11 + MySQL; lockfile Laravel 13.26.1; `.env.example` SQLite |
| Environment docs | Root README is a Lovable design brief. Real setup is `backend/README.md` + Phase 1 notes |
| Tests | Strong PHP feature suite; zero frontend/E2E; suite leaks `.env` |
| Naming | Generally clear. Spreadsheet “Lovable AI” vs Gemini is drift |
| Dead / abandoned | `src/lib/community-data.ts` seed groups + in-memory reports; `calendar-data.ts` unused by `calendar.tsx`; WhatsApp page; `src/lib/mcp/`; booking route redirects to mentors |
| Version drift | Laravel 11→13, MySQL→SQLite default, OpenAI-first specs vs Gemini-first code |

---

## 5. Deployment / configuration

| Item | Finding |
|---|---|
| `VITE_API_BASE_URL` | Unset → production API. Local audit used `.env.local` |
| CORS | Matches claimed `*.talimi.co` + Lovable preview + localhost 8080 |
| Cookies / tokens | SPA bearer; Sanctum stateful also enabled (`statefulApi()`) |
| HTTPS | Capacitor `cleartext: false`; production URLs https |
| Queue worker | Required for lectures, calendar remainder, optional email |
| Reverb | Separate process; port clash 8080 vs Vite documented in Phase 1 |
| Storage | `php artisan storage:link` not required for private disk; private files via signed routes |
| Scheduler | `calendar:sync`, `lectures:prune-uploads` — cron must run |
| Database | Local SQLite; docs still say MySQL 8 |
| Logging | Default Laravel; payment webhook logs full payload |
| Email | CRM + Laravel mail split |
| AI | Empty keys locally |
| Google | Empty keys locally |
| Capacitor | Always `beta.talimi.co` — store app is a production WebView, not a bundled SPA |
| Windows Vite | Lovable MCP path check — **dev portability**, not a Forge Linux build break |

---

## 6. Phase 1 TypeScript / lint — do not over-rank

- 3336 lint problems are almost all Prettier.
- One tsc error is a prop-type mismatch on the root error boundary.
- Neither is a P0 product defect.
