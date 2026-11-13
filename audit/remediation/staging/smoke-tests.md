# Staging smoke tests

Two layers. Neither needs a real account, neither writes data.

## 1. Automated, read-only: `e2e/smoke/staging-smoke.mjs`

Plain Node 18+ (global `fetch`), no Playwright, no npm packages. Only GET and OPTIONS (plus an optional unsigned empty POST to the payment webhook when `SMOKE_CHECK_WEBHOOK=1`, which must be rejected).

```bash
SMOKE_BASE_URL=https://<spa-host> \
SMOKE_API_URL=https://<api-host>/api/v1 \
SMOKE_EXPECT_PRODUCTION=1 SMOKE_CHECK_WEBHOOK=1 \
node e2e/smoke/staging-smoke.mjs
```
Exit code 0 = all pass, 1 = failures, 2 = missing variables.

| Check | Meaning |
|---|---|
| `/up` 200 | app boots, health route |
| `GET /plans` JSON with data | DB reachable, `PlanSeeder` ran |
| guest JSON 401 on `/dashboard`, `/courses`, `/summaries`, `/admin/stats` | auth gate (AUD-P2-023/025) |
| guest 401 JSON without an `Accept` header, no `Route [login]`/stack trace | AUD-P2-023 regression guard |
| error body has no `exception`/`file`/`trace` | `APP_DEBUG=false` (AUD-P2-031) |
| CORS preflight from the staging SPA origin allowed, with credentials | CORS env (`CORS_ALLOWED_ORIGINS`) |
| unknown origin not allowed | CORS not wildcard |
| localhost origin rejected (hard-fail with `SMOKE_EXPECT_PRODUCTION=1`) | production CORS has no localhost |
| `nosniff`, `X-Frame-Options`, `Referrer-Policy`, HSTS over HTTPS | batch 5 `SecurityHeaders` middleware |
| API is HTTPS (hard with `SMOKE_EXPECT_PRODUCTION=1`) | TLS in front |
| SPA `/login` and `/` render an HTML shell with scripts; build does not point at `api.talimi.co` by accident | frontend hosting and `VITE_API_BASE_URL` |
| webhook POST (optional) is 401/403/404/422, never 2xx | payments off |

Executed locally on 2026-11-10 against the disposable F-worktree (API :8506, Vite :8586): 16/16 pass without the production flag. With `SMOKE_EXPECT_PRODUCTION=1` it correctly FAILS 3 checks on localhost (localhost CORS origin, HSTS, HTTPS), which is the intended behaviour. It has NOT been run against any real staging host.

## 2. Manual checks (5-10 minutes, throwaway staging accounts only)

1. Register a student, log in, log out; log in again (token is revoked on logout).
2. Forgot password: with `MAIL_MAILER=log` the link is in `storage/logs/laravel.log`; with SMTP configured, check the inbox. The link must open `<spa-host>/reset-password?...`.
3. Create a course, upload a small PDF book, download it (signed URL, 30 minutes), confirm another account gets 404 for that book id.
4. Upload a 1-minute audio lecture: status goes queued -> transcribing -> summarized (needs `GEMINI_API_KEY`, see acceptance scenarios). With no key the lecture must fail with a readable reason, not hang.
5. `php artisan queue:failed` empty; `php artisan schedule:list` shows `calendar:sync` and `lectures:prune-uploads`.
6. Login brute-force guard: 11 wrong passwords for one email within a minute return 429 on the 11th.
7. Admin login (seeded account), open the admin dashboard and the moderation queue.
