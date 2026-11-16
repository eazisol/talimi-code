# Agent guidelines — Talimi

Monorepo layout: `frontend/` (React 19 + TanStack Start SSR), `backend/` (Laravel API), `mobile/` (Capacitor),
`e2e/` (Playwright), `docs/`, `audit/`. See [README.md](README.md) and [DEVELOPMENT.md](DEVELOPMENT.md).

- Run frontend commands from `frontend/`, backend commands from `backend/`, browser tests from the repo root.
- Never rewrite pushed Git history (no force pushes, no rebasing/amending/squashing of pushed commits).
- Never commit secrets: `.env`, `.env.local` and `backend/.env` stay local; only `*.example` files are tracked.
- Do not edit historical reports in `audit/`; add new reports under `audit/remediation/`.
- Tests that touch data must use a disposable database copy (`node e2e/run-all.mjs` does this); never write to
  `backend/database/database.sqlite` from tests.
- No real provider calls (AI, Google, payments, email) from tests — use the stubs in `e2e/support/`.
- After EVERY completed task, update `docs/TALIMI_PROJECT_PROGRESS.md` with: Task | Changes | Tests | Status | Blockers | Next.
  Keep it factual and concise; never mark a test as passed without evidence (the command or spec that ran, and its result).
  If a task explicitly prohibits all file changes, give the proposed update in the reply instead of writing it.
  Do not treat new or conflicting scope as approved; record it for client clarification.
