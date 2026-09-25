# Phase 1 — Local Environment Verification

**Project:** Talimi (repository `remix-of-talilmi-ai-learning-main`)  
**Audit date:** 2026-09-23  
**Machine:** Windows 10 (build 26200), PowerShell  
**Mode:** Audit only. Application source was not modified.  
**Local-only files created (ignored / runtime):** `.env.local`, `backend/.env`, `backend/database/database.sqlite`, local PHP `php.ini` from the WinGet PHP package, Composer in `%LOCALAPPDATA%\ComposerSetup`.

**Overall local-run verdict:** **PARTIAL.** The Laravel API starts, migrates, seeds, and answers local requests. The TanStack Start frontend **does not start or build on this Windows machine**. The complete product is therefore **not runnable end-to-end locally**.

The claimed-status spreadsheet `Talimi_Project_Status.xlsx` was **not found** in the repository or under `C:\Eazisols`. Status below is from the live tree and commands only.

---

## 1. Prerequisite versions

| Runtime | Documented | Observed on this machine | Status |
|---|---|---|---|
| Node.js | Root `README.md` says “Node.js and npm”. No `.nvmrc` / `engines` field. | **v22.22.3** | PASS (usable) |
| npm | Implied by `package.json` scripts | **11.18.0** | PASS |
| Bun | Not required | Not installed | NOT TESTABLE / unused |
| PHP | `backend/composer.json` requires `^8.3`. `backend/README.md` says PHP 8.3+. Docs still say “Laravel 11”. | **PHP 8.3.33** (ZTS, Win32) after WinGet install. Was missing from PATH at audit start. | PASS after install |
| Composer | `backend/README.md` requires Composer | **2.10.3** after local installer | PASS after install |
| Database | `backend/.env.example` defaults to **SQLite**. `backend/README.md` and `docs/backend-phase-1.md` still say **MySQL 8**. | SQLite via PHP `pdo_sqlite` / `sqlite3`. MySQL client not installed. | PASS (SQLite path used) |
| FFmpeg | `backend/README.md`: optional, audio duration | Not installed | WARNING (optional) |
| Redis | Configured in `backend/.env.example` but unused when cache/queue/session are `database` | Not installed | NOT TESTABLE / unused for documented local path |
| Git | — | **2.55.0.windows.4** | PASS |

**Framework / runtime (from lockfiles and source, not docs):**

| Layer | Actual technology | Evidence |
|---|---|---|
| Frontend framework | React 19 + TanStack Start + TanStack Router + Vite 8 | `package.json` |
| Frontend styling | Tailwind CSS 4, Radix UI | `package.json` |
| Frontend data | TanStack React Query 5 | `src/router.tsx`, `src/routes/__root.tsx` |
| Backend framework | **Laravel 13.26.1** (docs still say Laravel 11) | `backend/composer.lock` / `composer install` output |
| Auth | Laravel Sanctum 4 bearer tokens | `backend/composer.json`, `AuthController` |
| Queue | Database driver, `DB_QUEUE_RETRY_AFTER=2000` | `backend/.env.example`, `config/queue.php` |
| Cache / session | Database stores | `backend/.env.example` (`CACHE_STORE=database`, `SESSION_DRIVER=database`) |
| Realtime | Laravel Reverb + laravel-echo + pusher-js | `backend/composer.json`, `src/lib/realtime.ts` |
| Mobile | Capacitor 8 wrapper loading production URL | `mobile/capacitor.config.ts` |

**PHP extensions required for this project (enabled in the local WinGet `php.ini`):**  
`curl`, `fileinfo`, `gd`, `intl`, `mbstring`, `openssl`, `pdo_mysql`, `pdo_sqlite`, `sqlite3`, `sodium`, `zip`, plus built-ins (`json`, `tokenizer`, `xml`, `ctype`, `bcmath`).

WinGet’s PHP 8.3 package shipped **with no loaded `php.ini`**. Laravel cannot run until `php.ini-development` is copied to `php.ini` and the extensions above are uncommented. That is a local-runtime step, not an application-code change.

---

## 2. Installation steps performed

### 2.1 Toolchain (this machine had no PHP / Composer)

1. `winget install --id PHP.PHP.8.3` → PHP 8.3.33  
2. Copy `php.ini-development` → `php.ini` and enable extensions listed above  
3. Install Composer 2.10.3 to `%LOCALAPPDATA%\ComposerSetup\bin`  
4. Frontend: `npm install` from repo root  
5. Backend: `composer install` from `backend/`

### 2.2 Environment files

**Frontend** already had a root `.env` pointing at remote/production-oriented values (Supabase + Reverb host `api.talimi.co`). That file was **not overwritten**. A local override was added:

- `.env.local` (gitignored via `*.local`)
  - `VITE_API_BASE_URL=http://localhost:8000/api/v1`
  - local Reverb placeholders on port **8081** (avoids the documented 8080 clash with the Vite port)

**Backend** had no `.env`. Created `backend/.env` from `.env.example` with:

- `DB_CONNECTION=sqlite`
- `APP_URL=http://localhost:8000`
- `FRONTEND_URL=http://localhost:8080`
- `QUEUE_CONNECTION=database`, `CACHE_STORE=database`, `SESSION_DRIVER=database`
- `PAYMENTS_FAKE=true`
- `TALIMI_EMAIL_ENABLED=false` (audit rule: do not call the production email API)
- empty `GEMINI_API_KEY`, `OPENAI_API_KEY`, `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`
- local Reverb app id/key/secret (placeholders, not production)
- `REVERB_PORT=8081`, `REVERB_SERVER_PORT=8081`

`php artisan key:generate --force` wrote `APP_KEY` into `backend/.env`. The key is not reproduced here.

### 2.3 Database

```
New-Item backend/database/database.sqlite
php artisan migrate --force
php artisan db:seed --force
```

All **52 migrations** applied. Seeders ran: `PlanSeeder`, `CollegeSeeder`, `DemoStudentSeeder`, `MentorSeeder`, `AdminSeeder`, `ChatbotOptionSeeder`.

Seeded local accounts (from seeder output, not production credentials):

| Role | Email | Password source |
|---|---|---|
| Student | `demo@talimi.app` | `DemoStudentSeeder` / `backend/README.md` (`password`) |
| Mentor | `mentor@talimi.app` | `MentorSeeder` (`password`) |
| Admin | `admin@talimi.co` | `AdminSeeder` default (`ADMIN_SEED_PASSWORD` env, default printed by seeder) |

---

## 3. Startup commands and URLs

| Process | Command | Expected URL / port | Result |
|---|---|---|---|
| Laravel HTTP | `php artisan serve --host=127.0.0.1 --port=8000` | http://127.0.0.1:8000 | PASS — “Server running on [http://127.0.0.1:8000]” |
| Health | GET `/up` (from `backend/bootstrap/app.php`) | http://127.0.0.1:8000/up | PASS — HTTP 200 |
| API | `/api/v1/*` | http://127.0.0.1:8000/api/v1 | PASS for public + seeded login |
| Queue worker | `php artisan queue:work --tries=1 --timeout=30` | n/a | PASS — process stayed running; no jobs in queue |
| Reverb | `php artisan reverb:start --host=127.0.0.1 --port=8081` | ws://127.0.0.1:8081 | PASS — “Starting server on 127.0.0.1:8081 (localhost)” |
| Frontend dev | `npm run dev` (Vite, Lovable config port **8080**) | http://localhost:8080 | **FAIL** — see §6 |
| Scheduler | `php artisan schedule:list` | n/a | PASS — `calendar:sync` every 15 min; `lectures:prune-uploads` hourly |

The scheduler list only *declares* jobs. `php artisan schedule:work` / cron was not left running.

---

## 4. Command log

Every relevant command executed in this phase.

| # | Command | Result | Notes |
|---|---|---|---|
| 1 | `node -v` | PASS | v22.22.3 |
| 2 | `npm -v` | PASS | 11.18.0 |
| 3 | `bun -v` | FAIL / unused | `bun` not on PATH |
| 4 | `php -v` (first attempt) | FAIL | PHP not on PATH |
| 5 | `composer -V` (first attempt) | FAIL | Composer not on PATH |
| 6 | `sqlite3 --version` | WARNING | CLI missing; PHP `pdo_sqlite` later used |
| 7 | `mysql --version` | NOT TESTABLE | MySQL not installed; SQLite used instead |
| 8 | `ffmpeg -version` | WARNING | Optional; not installed |
| 9 | `git --version` | PASS | 2.55.0.windows.4 |
| 10 | Search for `Talimi_Project_Status.xlsx` in repo and `C:\Eazisols` | FAIL / MISSING | Input not present |
| 11 | `winget install --id PHP.PHP.8.3` | PASS | Installed 8.3.33 |
| 12 | Enable local `php.ini` + extensions | PASS | Required; package shipped with no ini |
| 13 | Composer installer → 2.10.3 | PASS | User-local install |
| 14 | `npm install` (repo root) | WARNING | Exit 0; 510 packages; deprecated `recharts@2.15.4`, `eslint@9.39.5`, `tsconfck@3.1.6`; 1 low-severity advisory; esbuild postinstall not auto-approved |
| 15 | `composer install` (`backend/`) | PASS | 140 packages from lockfile; Laravel **13.26.1** |
| 16 | `php artisan key:generate --force` | PASS | |
| 17 | `php artisan migrate --force` | PASS | 52 migrations, SQLite |
| 18 | `php artisan db:seed --force` | PASS | See seeded accounts above |
| 19 | `php artisan route:list --path=api/v1` | PASS | **203** API routes |
| 20 | `php artisan test` | FAIL | 375 tests, **351 passed**, **24 failed**, 1410 assertions, ~17s. See §7 |
| 21 | `npm run lint` | FAIL | **3336 problems (3316 errors, 20 warnings)**; almost all `prettier/prettier` |
| 22 | `npx tsc --noEmit` | FAIL | 1 error in `src/routes/__root.tsx` (`ErrorComponent` props vs `ErrorComponentProps`) |
| 23 | `npm run build` | FAIL | `@lovable.dev/mcp-js` Windows path assertion. See §6 |
| 24 | `npm run dev` | FAIL | Same `@lovable.dev/mcp-js` error as build |
| 25 | `php artisan serve --host=127.0.0.1 --port=8000` | PASS | |
| 26 | GET `http://127.0.0.1:8000/up` | PASS | 200 |
| 27 | GET `http://127.0.0.1:8000/api/v1/plans` | PASS | 200, seeded Free / Student / Provider |
| 28 | GET `http://127.0.0.1:8000/api/v1/colleges` | PASS | 200, seeded colleges |
| 29 | POST `http://127.0.0.1:8000/api/v1/auth/login` (`demo@talimi.app`) | PASS | 200, bearer token returned |
| 30 | GET `/api/v1/auth/me` with token | PASS | role `student`, plan `free`, usage `0/3` |
| 31 | GET `/api/v1/dashboard` with token | PASS | `counts.summaries = 2` (matches `DemoStudentSeeder`) |
| 32 | GET `/api/v1/dashboard` **without** token | FAIL / NONFUNCTIONAL | **HTTP 500** `Route [login] not defined.` Expected 401 JSON |
| 33 | GET `/api/v1/mentors` | PASS (HTTP) / PARTIAL (data) | 200 `{data:[], total:0}` — seeded mentor is not `publiclyVisible` because `users.provider_plan_active` is false (`MentorProfile::scopePubliclyVisible`) |
| 34 | POST `/api/v1/public/webhooks/payments` `{"event":"test"}` | PASS (stub) | 200 `{"received":true}` — no signature check (`WebhookController`) |
| 35 | `php artisan queue:work --once` then long-running worker | PASS | Worker starts |
| 36 | `php artisan reverb:start --host=127.0.0.1 --port=8081` | PASS | Process starts. End-to-end socket subscribe **NOT TESTABLE** without a running frontend |
| 37 | `php artisan schedule:list` | PASS | 2 scheduled commands |
| 38 | Mobile `npm run doctor` / iOS / Android builds | NOT TESTABLE | Capacitor wrapper targets production (`https://beta.talimi.co`); not required to prove local web stack |
| 39 | Live Gemini / OpenAI / Google OAuth / Drive / Calendar / WebXceed email | NOT TESTABLE LOCALLY | Credentials intentionally empty / email disabled |

---

## 5. Build results

### Frontend production build — FAIL

```
npm run build
error during build:
Error: @lovable.dev/mcp-js: routesDir "src/routes" must resolve under
C:/Eazisols/remix-of-talilmi-ai-learning-main,
got C:\Eazisols\remix-of-talilmi-ai-learning-main\src\routes
```

Evidence: `node_modules/@lovable.dev/mcp-js/dist/stacks/tanstack/vite.js` `assertContains()`. The plugin compares a POSIX-style project root with a Windows `path.resolve()` result. This blocks **both** `vite build` and `vite dev` on Windows.

Vite also warns: `vite-tsconfig-paths` is redundant (`resolve.tsconfigPaths`).

### TypeScript — FAIL

```
src/routes/__root.tsx(120,3): error TS2322
ErrorComponent props `{ error: Error }` is not assignable to `ErrorComponentProps`
(`error` is `unknown`).
```

### ESLint — FAIL

`npm run lint` → 3336 problems. Dominant rule: `prettier/prettier`. Remaining warnings: `react-refresh/only-export-components`, `react-hooks/exhaustive-deps`.

### Backend — no production asset build required

`backend/package.json` has Vite scripts for a stock Laravel UI. The product API does not depend on them. `composer install` completed and `artisan` runs. **PASS** for API runtime.

---

## 6. Runtime errors observed locally

1. **Frontend cannot boot on Windows** — `@lovable.dev/mcp-js` path check. Complete app UI is **NONFUNCTIONAL** on this OS until that plugin comparison is fixed or the frontend is run on a POSIX environment. Not fixed in this phase.
2. **Unauthenticated API 500** — `GET /api/v1/dashboard` without a token returns `Route [login] not defined` instead of JSON 401. Sanctum / auth middleware tries to redirect to a named `login` web route that does not exist (`backend/routes/web.php` only has `/`). This is a real API contract bug, visible without credentials.
3. **Seeded mentor is invisible on the public marketplace** — `GET /api/v1/mentors` returns `total: 0` after `MentorSeeder` because listing requires `provider_plan_active = true` (`MentorProfile.php` lines 64–78). Seeder sets `verification_status=approved` and `is_listed=true` only.
4. **Default frontend API target is production** — `src/lib/api.ts` falls back to `https://api.talimi.co/api/v1` when `VITE_API_BASE_URL` is unset. Root `.env` in this checkout did not define that variable. A local developer who only runs `npm i && npm run dev` (once the Windows plugin issue is gone) would still hit production unless `.env.example` is copied.
5. **Port collision in documented defaults** — Vite (Lovable config) uses **8080**; Reverb example also uses **8080**. Local audit moved Reverb to **8081**. `FRONTEND_URL` remains 8080 for password-reset / OAuth return links.

---

## 7. Backend test results

```
php artisan test
375 tests, 351 passed, 24 failed, 1410 assertions
```

### Failures that are likely caused by this audit’s local `.env`

`TALIMI_EMAIL_ENABLED=false` was set so the audit would not call `https://crm.webxceed.com/api/send-email`. `phpunit.xml` does **not** override that variable. Tests that `Http::fake()` the CRM endpoint then see no request:

- `Tests\Feature\NotificationEmailTest` — 20 failures (“An expected request was not recorded”)
- `Tests\Feature\AdminUsageResetTest::test_the_user_is_told_when_their_allowance_is_freed` — same pattern

These are **WARNING** relative to product quality: the suite is not isolated from local `.env`. They are **not** proof that email sending is broken when enabled.

### Failures that look like real product/test drift (independent of email flag)

| Test | Message | Preliminary reading |
|---|---|---|
| `Phase1ApiGapsTest::test_update_flashcard_validates_required_content` | expected 422, got 200 | `UpsertFlashcardRequest` uses `sometimes` on PUT, so a partial update is allowed. Test still expects both sides required. |
| `SummaryRichTextTest::test_it_strips_inline_styles_and_disallowed_elements` | HTML still contains `<div` | `config/purify.php` `summary` allowlist **permits** `div[style\|dir]`. Test / spec disagree. `backend/SPEC.md` says the allowlist is only p, br, h1–h4, strong, … — no `div`. |
| `SummaryRichTextTest::test_the_ai_pipeline_populates_markdown_and_leaves_html_null` | `content_html` is `'<h1>Generated notes</h1>'` not null | `ProcessLectureJob` writes HTML via `MarkdownService::toHtml()`. Spec/test still say the pipeline leaves `content_html` null. |

No frontend automated test script exists in root `package.json`.

---

## 8. Missing configuration and external dependencies

Required for **full** product functionality. Empty in this local audit on purpose.

| Integration | Env / config | Local status |
|---|---|---|
| Gemini (default AI) | `GEMINI_API_KEY`, model ids in `config/services.php` | NOT TESTABLE LOCALLY |
| OpenAI (optional driver) | `SUMMARY_MODEL=openai`, `OPENAI_API_KEY` | NOT TESTABLE LOCALLY |
| Google OAuth / Drive / Calendar | `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_REDIRECT_URI` | NOT TESTABLE LOCALLY |
| WebXceed transactional email | `TALIMI_EMAIL_*` | Disabled locally. Default key is committed in `backend/.env.example` and `config/services.php` — secret values are not copied into this report |
| Laravel Reverb (browser subscribe) | `VITE_REVERB_*` + running `reverb:start` | Server process PASS; client subscribe NOT TESTABLE without frontend |
| Fake payments | `PAYMENTS_FAKE=true` | Local path available; no real gateway |
| Payment webhook | `POST /api/v1/public/webhooks/payments` | Stub only; no signature verification |
| AWS S3 | `AWS_*` | Unused; `FILESYSTEM_DISK=local` / `private` disk |
| Redis | `REDIS_*` | Unused on documented local path |
| Supabase | Root `.env` `SUPABASE_*` / `VITE_SUPABASE_*` | Lovable MCP leftover (`src/lib/mcp/`), **not** the student API |
| Capacitor / stores | `mobile/` | Loads `https://beta.talimi.co` — NOT TESTABLE as a local stack |
| FFmpeg | optional duration probe | WARNING |

---

## 9. Documentation vs reality

| Claim | Source | Actual |
|---|---|---|
| Root README is a setup guide | `README.md` | It is the original Lovable **design brief**. Only last lines mention `npm i` / `npm run dev`. Backend is undocumented there. |
| Laravel 11 + MySQL 8 | `backend/README.md`, `backend/SPEC.md`, `docs/backend-phase-1.md` | Laravel **13**, `.env.example` SQLite |
| Frontend default API | `docs/backend-phase-1.md` | Code default is `https://api.talimi.co/api/v1` (`src/lib/api.ts`) |
| Reverb + Vite both on 8080 | `.env.example` files | Collision |
| `Talimi_Project_Status.xlsx` | Client input list | **MISSING** from this checkout |

---

## 10. Reproducible local setup procedure (what actually worked)

Do this on a clean Windows machine. Do **not** use production keys.

1. Install **Node 22+** and **PHP 8.3+** with extensions listed in §1. Install **Composer 2**.  
2. Copy `backend/.env.example` → `backend/.env`. Keep `DB_CONNECTION=sqlite`. Set `TALIMI_EMAIL_ENABLED=false` unless you intend to hit the CRM API. Leave AI/Google keys empty. Move Reverb to **8081** if you will also run Vite on 8080.  
3. `touch backend/database/database.sqlite` (or `New-Item`).  
4. `cd backend && composer install && php artisan key:generate && php artisan migrate && php artisan db:seed`.  
5. Copy `.env.example` → `.env.local` at repo root with `VITE_API_BASE_URL=http://localhost:8000/api/v1`.  
6. `npm install`.  
7. Start: `php artisan serve` (8000), `php artisan queue:work`, optional `php artisan reverb:start` (8081).  
8. Frontend: `npm run dev` is expected on **http://localhost:8080** per `@lovable.dev/vite-tanstack-config`. **On this Windows checkout that command fails** (see §6). A POSIX environment or a plugin path-fix is required before the UI can be verified.

**Demo login against the local API:** `demo@talimi.app` / `password`.

---

## 11. What is and is not proven

| Claim | Status |
|---|---|
| Backend dependencies install | VERIFIED COMPLETE |
| SQLite migrate + seed | VERIFIED COMPLETE |
| Local API process + public routes + demo login + dashboard | VERIFIED COMPLETE |
| Unauthenticated protected route returns a correct 401 | NONFUNCTIONAL (500) |
| Queue worker process starts | VERIFIED COMPLETE (idle) |
| Reverb process starts | VERIFIED COMPLETE (idle) |
| Lecture AI pipeline | NOT TESTABLE (no AI key; no worker job exercised with audio) |
| Google / email / payments live | NOT TESTABLE LOCALLY |
| Frontend install | VERIFIED COMPLETE (with warnings) |
| Frontend lint / tsc / build / dev | NONFUNCTIONAL on this Windows machine |
| Complete app (UI + API) locally | PARTIAL / NONFUNCTIONAL as a pair |
| Status spreadsheet comparison | MISSING input |

---

## 12. Files generated in this phase

- `audit/01-local-environment.md` (this file)
- `audit/02-architecture-review.md`
- `audit/architecture-inventory.md`
