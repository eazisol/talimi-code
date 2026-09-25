# Local run verification

**Date:** 25 September 2026  
**Mode:** Environment verification only — no product remediation  
**Repository:** `remix-of-talilmi-ai-learning-main`

---

## 1. Overall result

**PASS**

The complete local stack (Laravel API + SQLite + queue worker + Reverb + Vite frontend) starts and works together. Local login, authenticated APIs, dashboard, and main student routes render against `127.0.0.1:8000`. Frontend validation commands remain green. Live Gemini/Google/email/payment integrations were intentionally **not** exercised.

---

## 2. Runtime versions

| Tool | Version / status |
|---|---|
| Node | v22.22.3 |
| npm | 11.18.0 |
| PHP | 8.3.33 (ZTS) |
| Composer | 2.10.3 |
| Database | **SQLite** (`backend/database/database.sqlite`) |
| Bun | Not installed / not required |
| MySQL | Not installed / not required for local path |
| Redis | Not installed / not required (`CACHE_STORE=database`) |
| FFmpeg | Not installed (optional for duration probe) |
| Java | Present but not required for web local run |
| Python | 3.12.10 (not required for app) |
| Docker | 29.6.1 (not used for this local run) |

---

## 3. Services started

| Service | Command | URL/Port | Result |
|---|---|---|---|
| Laravel API | `php artisan serve --host=127.0.0.1 --port=8000` | http://127.0.0.1:8000 | **PASS** (`GET /up` 200, `/api/v1/plans` 200) |
| Frontend (Vite) | `npm run dev` | http://localhost:8080 | **PASS** |
| Queue worker | `php artisan queue:work --tries=1 --timeout=30` | n/a (database queue) | **PASS** (process running, idle, no config crash) |
| Reverb | `php artisan reverb:start --host=127.0.0.1 --port=8081` | ws://127.0.0.1:8081 | **PASS** (`Starting server on 127.0.0.1:8081`) |

---

## 4. Database

| Item | Detail |
|---|---|
| Type | SQLite |
| Path | `backend/database/database.sqlite` |
| Connection | `DB_CONNECTION=sqlite` |
| Migrations | All applied (`Nothing to migrate`; status shows latest migrations Ran) |
| Seed data | Present — users: student `demo@talimi.app`, mentor `mentor@talimi.app`, admin `admin@talimi.co`, plus audit user; **2** summaries, **1** course, **4** users |
| Preserve policy | Existing local DB kept; `migrate:fresh` **not** used |

Laravel about: Laravel **13.26.1**, env `local`, debug on, queue/cache/session = database, broadcast = reverb.

---

## 5. Authentication smoke test

| Check | Result |
|---|---|
| Login page loads | **PASS** |
| Local login (seeded student) | **PASS** (API + browser) |
| `GET /auth/me` | **PASS** (role student) |
| Dashboard authenticated | **PASS** (seeded summaries/courses visible) |
| Logout | **PASS** (browser returned to login; token cleared) |
| Protected route unauthenticated | **PASS** (`/dashboard` → “Sign in to continue”) |
| Admin as student | **PASS** (“You don't have access to this area”); API `/admin/stats` → **403** |

Password not recorded in this report.

---

## 6. Main frontend route smoke test

| Route | Result | Notes |
|---|---|---|
| `/login` | PASS | |
| `/dashboard` | PASS | Seeded streak/goal/summaries/courses |
| `/summaries` | PASS | 2 summaries |
| `/courses` | PASS | Intro CS course |
| `/books` | PASS | Empty books UI |
| `/study` | PASS | Study tools (flashcards/glossary entry) |
| `/community` | PASS | Forum empty (“No discussions found”) |
| `/mentors` | PASS | Loads; marketplace empty (seed `provider_plan_active` false — known audit note) |
| `/sessions` | PASS | |
| `/calendar` | PASS | |
| `/profile` | PASS | |
| `/folders` | PASS | |
| `/admin` (student) | PASS | Access denied UI |

Flashcards/glossary covered via `/study` + API `/decks` 200, `/glossary` 200.

---

## 7. API connectivity

| Check | Result |
|---|---|
| Frontend `API_BASE_URL` | `http://127.0.0.1:8000/api/v1` |
| `.env.local` | `VITE_API_BASE_URL=http://127.0.0.1:8000/api/v1` |
| Browser fetch hosts | All probed endpoints hit `127.0.0.1:8000` |
| Production `api.talimi.co` | **None observed** |
| Production `beta.talimi.co` | **None observed** in browser API traffic |

Authenticated probe sample: `/auth/me` 200, `/dashboard` 200, `/summaries` 200, `/courses` 200, `/books` 200, `/decks` 200, `/glossary` 200, `/forum/threads` 200, `/mentors` 200, `/sessions` 200, `/admin/stats` 403.

---

## 8. Realtime status

| Item | Result |
|---|---|
| Reverb process | **PASS** — listening `127.0.0.1:8081` |
| Frontend env | `VITE_REVERB_HOST=127.0.0.1`, port `8081`, scheme `http`, key `local-dev-key` |
| Backend env | Matching Reverb host/port/scheme/key |
| Browser websocket subscribe | Not fully signed off in this pass (Echo only connects when key+token present and UI opens a channel). Server start verified. No production WS host used. |

---

## 9. Storage / upload status

| Item | Result |
|---|---|
| `storage/app/private` | Present |
| `storage/app/public` | Present |
| `storage/framework`, `storage/logs` | Present |
| `public/storage` symlink | **Not linked** (`php artisan about` → NOT LINKED) |
| Architecture note | App uses **private** disk for lectures/books; public link **not required** for current local boot |
| Live upload of a lecture file | Not performed (would not exercise AI without keys); storage dirs writable for bootstrap |

---

## 10. Frontend validation

| Command | Result |
|---|---|
| `npm install` | PASS (1 low npm audit advisory; esbuild allow-scripts warn) |
| `npm run dev` | PASS |
| `npx tsc --noEmit` | PASS |
| `npm run lint` | PASS (0 errors, 11 `react-refresh` warnings) |
| `npm run build` | PASS |

---

## 11. Backend tests

```
php artisan test
```

| Metric | Value |
|---|---|
| Tests | **375** |
| Passed | **351** |
| Failed | **24** |
| Assertions | **1410** |
| Exit | 1 (failures) |

### Classification of failures (no fixes applied)

| Class | Count | Notes |
|---|---|---|
| Existing known audit — email env leakage | ~21 | `TALIMI_EMAIL_ENABLED=false` in local `.env` inherited by PHPUnit; `Http::fake` sees no CRM call |
| Existing known audit — flashcard PUT contract | 1 | Test expects 422; API returns 200 with `sometimes` rules |
| Existing known audit — Purifier / HTML pipeline | 2 | Allowlist/`content_html` vs stale test expectations |
| New regression | **0** | Matches prior audit appendix |
| Environment/config for boot | N/A | Suite runs; failures are expected under current local email flag |

---

## 12. External integrations

| Integration | Status |
|---|---|
| Gemini | **NOT LIVE TESTED** (key empty; app boots) |
| OpenAI | **NOT LIVE TESTED** (key empty) |
| Google OAuth | **NOT LIVE TESTED** (client empty) |
| Google Calendar | **NOT LIVE TESTED** |
| Google Drive | **NOT LIVE TESTED** |
| WebXceed / CRM email | **NOT LIVE TESTED** (`TALIMI_EMAIL_ENABLED=false`) |
| Payments provider | **NOT LIVE TESTED** (`PAYMENTS_FAKE=true`; product excluded) |
| WhatsApp | **NOT LIVE TESTED** (UI stub only) |

Missing credentials do not prevent API/frontend startup.

---

## 13. Existing issues observed (record only — not fixed)

1. PHPUnit 24 failures (email hermeticity + stale contracts) — known from audit.  
2. Seeded mentor not publicly listed (`provider_plan_active` false).  
3. Community forum empty after seed (no demo threads).  
4. Capacitor still points at `https://beta.talimi.co` (`mobile/capacitor.config.ts`).  
5. Password reset remains broken at API (known P1; not retested as a fix).  
6. `public/storage` not linked — acceptable for private-disk architecture.  
7. Optional FFmpeg CLI not installed.  
8. Vite console advisory about exporting `MySessions` from a route file (bundle split warning).  
9. Working tree still contains frontend remediation/prettier changes from prior phase (not reset).

---

## 14. Commands to run the full project locally

Prerequisites: Node 22+, PHP 8.3+, Composer 2+, SQLite PHP extensions.

### One-time setup

```bash
# Frontend
npm install
# ensure .env.local has:
# VITE_API_BASE_URL=http://127.0.0.1:8000/api/v1
# VITE_REVERB_APP_KEY=local-dev-key
# VITE_REVERB_HOST=127.0.0.1
# VITE_REVERB_PORT=8081
# VITE_REVERB_SCHEME=http

# Backend
cd backend
composer install
# copy .env.example → .env if missing; keep DB_CONNECTION=sqlite
# leave GEMINI/OPENAI/GOOGLE keys empty; TALIMI_EMAIL_ENABLED=false for local
php artisan key:generate
# create empty database file if needed: database/database.sqlite
php artisan migrate
php artisan db:seed
```

### Daily startup (four terminals)

**Terminal 1 — API**

```bash
cd backend
php artisan serve --host=127.0.0.1 --port=8000
```

**Terminal 2 — Queue**

```bash
cd backend
php artisan queue:work --tries=1 --timeout=30
```

(Production lecture jobs need `--timeout=1800`; local idle verification used 30.)

**Terminal 3 — Reverb**

```bash
cd backend
php artisan reverb:start --host=127.0.0.1 --port=8081
```

**Terminal 4 — Frontend**

```bash
npm run dev
```

Open: http://localhost:8080  
API: http://127.0.0.1:8000  

Scheduler (optional local): `php artisan schedule:list` shows `calendar:sync` every 15m and `lectures:prune-uploads` hourly. Production needs cron / `schedule:work`.

---

## 15. Final conclusion

**Yes — another developer can clone, configure local env files, install lockfile dependencies, migrate/seed SQLite, and run the four processes above to use the application locally against the Laravel API.**

Frontend boot/build/type/lint remain healthy after the prior remediation. Live AI/Google/email/payment behaviour still requires separate non-production credentials and is correctly left **NOT LIVE TESTED**. Remaining audit defects (password reset, webhook, plan minutes, etc.) do not block this local web stack from starting.
