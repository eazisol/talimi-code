# Talimi AI Learning

AI-powered learning platform for students: upload lectures, get AI summaries, organise them by course,
study with flashcards, find mentors and book sessions. Roles: Student, Mentor, Admin. UI languages: EN / AR / HE (RTL supported).

## Repository layout

```
.
├── frontend/   React 19 + TanStack Start (SSR) app: src/, public/, package.json, vite.config.ts, vercel.json
├── backend/    Laravel 13 API (PHP 8.3)           — see backend/README.md
├── mobile/     Capacitor 8 Android/iOS wrapper    — see mobile/README.md
├── e2e/        Playwright browser regression suite — see e2e/README.md
├── docs/       Project documentation (backend spec, design brief, status sheet, historical plans)
├── audit/      Audit reports, remediation history, feature tracker
├── AGENTS.md   Guidelines for coding agents
└── DEVELOPMENT.md  Tech stack, environment setup, run commands
```

Each module is self-contained: `frontend/` and `mobile/` have their own `package.json` and lockfile
(npm), `backend/` uses Composer, and `e2e/` reuses the Playwright install found by `e2e/run.mjs`.

## Quick start

```sh
# Backend (http://127.0.0.1:8000/api/v1)
cd backend
composer install
cp .env.example .env && php artisan key:generate
php artisan migrate
php artisan serve

# Frontend (http://localhost:8080)
cd frontend
cp .env.example .env.local      # then adjust VITE_API_BASE_URL
npm ci
npm run dev
```

## Common commands

| Area | Command | Run from | Purpose |
| --- | --- | --- | --- |
| Frontend | `npm run dev` | `frontend/` | Dev server |
| Frontend | `npm run build` | `frontend/` | Production build (Cloudflare preset by default) |
| Frontend | `npm run build:node` | `frontend/` | Self-hosted Node server build (`.output/`) |
| Frontend | `npx tsc --noEmit` | `frontend/` | Type check |
| Frontend | `npm run lint` | `frontend/` | ESLint |
| Backend | `php artisan test` | `backend/` | PHPUnit suite |
| Backend | `php artisan route:list` | `backend/` | Route registration |
| E2E | `node e2e/run-all.mjs` | repo root | Full browser regression on a disposable DB copy, starts/stops API, Vite and stubs itself |
| E2E | `node e2e/run-all.mjs --only auth.spec` | repo root | A subset of specs |
| Mobile | `npm run sync` | `mobile/` | Sync Capacitor config to native projects |

## Deployment (Vercel)

Create the Vercel project with **Root Directory = `frontend`**. `frontend/vercel.json` sets
`npm ci` and `NITRO_PRESET=vercel npm run build`; Nitro then emits the Vercel Build Output
(`.vercel/output`) with an SSR function. Set `VITE_API_BASE_URL` and the `VITE_REVERB_*` variables
(see `frontend/.env.example`) in the Vercel project; they are inlined at build time.

## Documentation

- [DEVELOPMENT.md](DEVELOPMENT.md) — stack, requirements, mobile and local-run details
- [AGENTS.md](AGENTS.md) — rules for coding agents
- [backend/README.md](backend/README.md), [backend/SPEC.md](backend/SPEC.md) — API
- [e2e/README.md](e2e/README.md) — browser tests
- [docs/](docs/) — backend phase spec, original design brief, project status sheet, historical plans in `docs/plans/`
- [audit/](audit/) — audit and remediation history
