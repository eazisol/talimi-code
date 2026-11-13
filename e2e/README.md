# Talimi browser regression suite (Playwright)

End-to-end checks that run a real Chromium against a running Laravel API and Vite frontend.
Nothing here is a project dependency: `package.json` is untouched and Playwright runs from
an existing install or the offline npx cache.

| Spec | Flow |
| --- | --- |
| `specs/auth.spec.ts` | 1. Login / logout, token stored and cleared, token revoked server-side, guests gated on protected routes |
| `specs/password-reset.spec.ts` | 2. Forgot password, reset link read from the Laravel mail log, new password works / old fails, generic response for unknown email, bad / used / incomplete links |
| `specs/books.spec.ts` | 3. Book PDF upload through the UI; API check that another user's `course_id` is rejected (422) and an own course is accepted |
| `specs/summaries-filter.spec.ts` | 4. New course / folder appears in the Summaries filter without a full reload (also from another tab on refocus) |
| `specs/checkout.spec.ts` | 5. With payments disabled, Confirm plan shows "Payments are currently unavailable" (503) without crashing; pricing links render |
| `specs/mobile-rtl.spec.ts` | 6. 390x844 phone: no horizontal overflow, menu sheet navigation, key pages render, language switcher state; Arabic sets `<html dir="rtl">` |
| `specs/error-states.spec.ts` | 7. Wrong password, 404 page, API 500 / network failure (via `page.route`), and session survival across transient `/auth/me` failures (503 / 429 / network / aborted) vs. a real 401 |

Screenshots go to `e2e/artifacts/` (gitignored), together with the HTML report
(`e2e/artifacts/html-report`), `results.json` and failure traces.

## 1. Prerequisite servers

Defaults use ports **8300** (API) and **8380** (frontend) so they never clash with a normal
dev setup on 8000 / 8080.

Backend `.env` (local, never production):

- `MAIL_MAILER=log` - reset emails are written to `backend/storage/logs/laravel.log`.
- `FRONTEND_URL=http://localhost:8380` - reset links must point at the frontend under test.
- `PAYMENTS_FAKE` unset or `false` - flow 5 expects payments to be unavailable (it skips itself if the API accepts checkouts).
- `TALIMI_EMAIL_ENABLED=false`, AI / Google keys empty - nothing external is called.
- Use a throwaway SQLite copy: the suite registers new `@example.test` users, courses, folders and books on every run.

```powershell
# Terminal 1 - API
cd backend
php artisan serve --host=127.0.0.1 --port=8300

# Terminal 2 - frontend (run from frontend/). VITE_API_BASE_URL must equal E2E_API_URL.
cd frontend
$env:VITE_API_BASE_URL = "http://127.0.0.1:8300/api/v1"
node node_modules/vite/bin/vite.js dev --config ../e2e/vite.e2e.config.ts --port 8380 --strictPort
```

`e2e/vite.e2e.config.ts` only wraps `frontend/vite.config.ts` and moves Vite's dependency
cache to the OS temp dir (so a worktree whose `node_modules` is shared never rewrites
another checkout's cache). Plain `npx vite dev --port 8380 --strictPort` also works.
Queue worker and Reverb are not needed.

## 2. Run

```powershell
node e2e/run.mjs                        # whole suite
node e2e/run.mjs --grep "Flow 2"        # one flow
node e2e/run.mjs books.spec             # one file (filter matched against the spec path)
$env:E2E_HEADED = "1"; node e2e/run.mjs # watch it in a window
```

`run.mjs` finds Playwright (env `E2E_PLAYWRIGHT_DIR`, a `frontend/node_modules` install, or the
offline npx cache under `%LOCALAPPDATA%\npm-cache\_npx`), registers a tiny ESM resolve hook so
specs can `import ... from "@playwright/test"` without it being in `package.json`, and runs
`playwright test --config e2e/playwright.config.mjs`. Browsers are never downloaded - Chromium
must already be in the `ms-playwright` cache.

Equivalent manual invocation:

```powershell
$env:E2E_PLAYWRIGHT_DIR = "<path>\node_modules\playwright"
$env:NODE_OPTIONS = "--import file:///<repo>/e2e/support/pw-register.mjs"
node "$env:E2E_PLAYWRIGHT_DIR\cli.js" test --config e2e/playwright.config.mjs
```

## 3. Environment variables

| Variable | Default | Purpose |
| --- | --- | --- |
| `E2E_BASE_URL` | `http://localhost:8380` | Frontend the browser opens |
| `E2E_API_URL` | `http://127.0.0.1:8300/api/v1` | API used for setup calls and route matching; must match the frontend's `VITE_API_BASE_URL` |
| `E2E_MAIL_LOG` | `backend/storage/logs/laravel.log` | Where reset emails are read from |
| `E2E_HEADED` | (unset) | `1` = show the browser |
| `E2E_PLAYWRIGHT_DIR` | auto | Playwright package directory |
| `E2E_VITE_CACHE_DIR` | OS temp | Vite cache for `vite.e2e.config.ts` |

To re-run against the normal dev ports:

```powershell
$env:E2E_BASE_URL = "http://localhost:8080"; $env:E2E_API_URL = "http://127.0.0.1:8000/api/v1"
node e2e/run.mjs
```

(then `FRONTEND_URL` in the backend `.env` must be `http://localhost:8080`).

## 4. Notes

- Specs run serially (`workers: 1`): they share one API and its per-user rate limits.
- Each test registers its own users through `POST /auth/register`; no seeded passwords are used.
- `gotoApp()` waits for hydration and network idle. Interacting earlier submits server-rendered
  forms natively.
- Lint: `npx eslint e2e` (repo config, no changes).

## Language matrix

New specs (`lang-matrix`, `matrix-flows`, `matrix-language`, `matrix-access`) check the app in
English / Arabic / Hebrew on a 1280x800 desktop and a 390x844 phone. Helpers live in
`support/lang.ts`.

- `lang-matrix.spec.ts`: login, forgot / reset password (real emailed link), dashboard + sidebar /
  bottom-nav / menu-sheet navigation, courses, books (PDF upload on desktop), summaries filter,
  folders, checkout (503), pricing, 404. Every page asserts `<html lang/dir>`, no horizontal
  overflow, no raw translation keys / `undefined` / `NaN`, and no page or console errors.
  Ignored console noise: the browser's "Failed to load resource" line for 4xx/5xx fetches and
  failed Reverb WebSocket connections (Reverb is not running locally).
- `matrix-flows.spec.ts`: wrong password, logout, reset flow, bad links, 404, API 500 and network
  failure per language (language-independent assertions: roles, URLs, non-empty alerts).
- `matrix-language.spec.ts`: language switcher persistence (guest localStorage, account profile
  locale, fresh browser context + login, phone menu sheet).
- `matrix-access.spec.ts`: guest gates, student vs admin (API 403 + no-access UI), deep-link reload.
- Authenticated pages use the language stored on the account; guest pages use `talimi-lang` in
  localStorage. Accounts are per language x viewport because the API allows 60 requests per user
  per minute (a 429 on `/auth/me` currently signs the user out).
- Confirmed product gaps are `test.fail()` with a comment (phone cannot reach page actions; checkout
  and pricing copy not localised).

## Cross-module flows (batch 4, Agent G)

`specs/flow-*.spec.ts` follow whole journeys across modules with two or more independent users
per scenario, plus an API-level security matrix. Helpers live in `support/roles.ts` and
`support/flow-*.ts`; local provider stubs in `support/stubs/` (see its README).

| Spec | Journey |
| --- | --- |
| `flow-recording-ai` | a+b. WAV upload -> queue worker -> AI summary -> Ask AI / quiz; failure + retry; ownership; summary page EN/AR/HE, desktop + phone |
| `flow-mentor-marketplace` | c. mentor application -> admin approve / reject -> public listing; plan-inactive hidden; listing UI EN/AR/HE |
| `flow-booking` | d. availability -> booking -> accept; double-booking by a second student rejected; decline/cancel frees the slot |
| `flow-session-messaging` | e. messaging -> completion -> review -> mentor earnings; outsider denied |
| `flow-forum-moderation` | f. post -> report -> admin hide / dismiss / ban -> persisted after reload |
| `flow-calendar-google` | g. booking on both calendars; Google mirror/update/delete/no duplicates/disconnect against fake-google |
| `flow-permissions` | guest 401 / role 403 / cross-user 403-404 sweep over `php artisan route:list --json`; fails on any 5xx or data leak |

**Roles helper** (`support/roles.ts`): `createStudent`, `createMentor({verification, planActive, listed,
availability})`, `createAdmin`, `freshToken`, `seedReadyLecture`, `forceSessionStatus`. Users are
registered through the public API and elevated with `php artisan tinker --execute` in
`E2E_BACKEND_DIR` (default `<repo>/backend`; its `.env` DB is the only database touched; `E2E_PHP`
overrides the php binary). Never point it at a real database.

**Gates**

| Variable | Meaning |
| --- | --- |
| `E2E_STUBS=1` | Backend + worker were started with the stub base URLs (`GEMINI_BASE_URL`, `GOOGLE_API_BASE`, ...). Without it the stub-driven tests are skipped. Needs Agent B/F config keys. |
| `E2E_BATCH4=1` | Enables the single steps marked `test.fixme` until batch 4 features are merged (named in each test). |
| `E2E_GEMINI_PORT` / `E2E_GOOGLE_PORT` | Stub ports (8497 / 8498). The specs start them themselves. |

**Run everything** (API + frontend already running as in section 1; add the stub env to the API
process for the stub specs):

```powershell
$env:E2E_BASE_URL = "http://localhost:8487"; $env:E2E_API_URL = "http://127.0.0.1:8407/api/v1"
$env:E2E_MAIL_LOG = "<worktree>/backend/storage/logs/laravel.log"
node e2e/support/stubs/selfcheck.mjs      # stub contract check, no servers needed
node e2e/run.mjs flow-                    # all flows (stub steps skipped)
$env:E2E_STUBS = "1"; $env:E2E_BATCH4 = "1"; node e2e/run.mjs flow-   # integrated tree
```

`flow-permissions` honours `Retry-After` and uses a fresh token every 8 requests (several routes
share one per-user throttle counter), so the full sweep takes a few minutes.

## One-command full run and cross-module journeys (batch 5, Agent G)

```powershell
node e2e/run-all.mjs [--backend <dir>] [--db-source <sqlite file>] [--only a,b] [--phases base,legacy,fake]
                     [--api-port N] [--fe-port N] [--stub-port N] [--cache-suffix g] [--keep] [--list] [-- <extra playwright args>]
```

`run-all.mjs` copies the backend's SQLite DB to a scratch file (`DB_DATABASE`, the original and `.env` are
never touched), starts `php artisan serve --no-reload` and Vite (private cache dir) on free ports, runs the
phases one after another (never two Playwright processes on one DB), restarts ONLY the API between phases
with the phase's process env, tears everything down by PID (`taskkill /T` on Windows) and prints a
per-phase, per-file and total summary; exit code 1 on any failure.

| Phase | Stubs started | API process env | Specs |
| --- | --- | --- | --- |
| `base` | none | `GEMINI_*`, `OPENAI_*`, `GOOGLE_*` removed from the process env (`.env` keys stay blank) | every spec not listed below |
| `legacy` | `ai-stub.mjs`, `google-stub-f.mjs` | `GEMINI_BASE_URL`, `GOOGLE_*` -> those stubs; specs get `GOOGLE_STUB_URL` | `ai-summary`, `calendar-google` |
| `fake` | `fake-gemini.mjs`, `fake-google.mjs` | `GEMINI_BASE_URL`, `GOOGLE_*` -> fake stubs; specs get `E2E_STUBS=1`, `E2E_GEMINI_PORT`, `E2E_GOOGLE_PORT` | specs that use `flow-stubs` / `E2E_STUBS` |

A spec is assigned by a header comment `// e2e-phase: base|legacy|fake` (first 2000 chars), else by content
(`flow-stubs`/`E2E_STUBS` -> fake, `AI_STUB`/`GOOGLE_STUB_URL`/`ai-stub` -> legacy), else `base`.
New phases are one more entry in the `PHASES` table. `--list` shows the assignment without running.

Specs added in batch 5 (Agent G): `b5-flow-guest` (landing -> pricing -> sign-up wizard, student and mentor,
EN/AR/HE x desktop/phone), `b5-flow-mentor-student` (find -> book -> accept -> chat -> calendar -> complete ->
review in two browser contexts), `b5-flow-admin-moderation` (forum queue + session reviews in the admin UI),
`b5-flow-student-day` (fake phase: recording -> summary -> flashcards -> book -> course -> calendar -> dashboard).

Notes for authors: the Messages pages long-poll, so `gotoApp()` (network idle) never settles there -- wait for
hydration only. `php artisan serve` is single-threaded on Windows, so a long-poll can delay a send by up to
~25 s; give message assertions generous timeouts and leave the page when done.
