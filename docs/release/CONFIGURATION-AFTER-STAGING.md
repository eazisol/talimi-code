# Configuration after staging deploy (owner checklist)

**Scope:** secrets and integration env vars set **after** code is on the host.  
**Never** put secret values in Git, chat tickets that get committed, or this file.  
**Do not** run Setup-Server/Harden Apply, enable queue/Reverb workers, or flip production from this document alone.

Previously shared API keys / passwords / client secrets must be treated as **exposed** — rotate before live use, then set only on the host (or Vercel for public `VITE_*`).

Deploy scripts leave `backend/.env` untouched. Empty provider keys keep integrations disabled (safe default).

## Verified Google OAuth callback (code + `php artisan route:list`)

| Item | Value |
|---|---|
| Route | `GET\|HEAD api/v1/auth/google/callback` → `GoogleAuthController@callback` |
| Staging redirect URI to register in Google Cloud | `https://api-staging.talimi.co/api/v1/auth/google/callback` |
| Env that must match that URI | `GOOGLE_REDIRECT_URI` (and `APP_URL=https://api-staging.talimi.co`) |
| SPA after login | `FRONTEND_URL` → `https://staging.talimi.co` |
| Drive/Calendar finalize (CSRF) | `POST /api/v1/auth/google/confirm-link` (authenticated); SPA `/auth/google/complete` |
| Mobile deep link (Capacitor) | `co.talimi.mobile://auth/callback` (separate redirect if used) |

### Required OAuth scopes (from `GoogleService`)

| Intent | Scopes |
|---|---|
| Login | `openid`, `profile`, `email` |
| Drive | + `https://www.googleapis.com/auth/drive.readonly` |
| Calendar | + `https://www.googleapis.com/auth/calendar.events` |

Google Cloud staging project: OAuth Web client; **Calendar API** and **Drive API** enabled (client confirmed); consent screen test users until production verification; `drive.readonly` is restricted for production verification later.

## Where values live

| Surface | What to set | Where |
|---|---|---|
| Windows VPS (API) | `GEMINI_*`, `GOOGLE_*`, `MAIL_*` / `TALIMI_EMAIL_*`, `REVERB_*`, `BROADCAST_*`, queue/rescue flags | Host-only `C:\Talimi-Staging\...\backend\.env` — never committed |
| Vercel (SPA) | `VITE_API_BASE_URL`, `VITE_REVERB_APP_KEY`, `VITE_REVERB_HOST`, `VITE_REVERB_PORT`, `VITE_REVERB_SCHEME` | Staging frontend project; **public Reverb key only** — never `REVERB_APP_SECRET` |
| GitHub Actions | Deploy tokens only | Repo secrets — not app provider keys |

## Copy-ready staging `.env` families (names + non-secret literals only)

### Gemini AI
```
SUMMARY_MODEL=gemini
GEMINI_API_KEY=
GEMINI_SUMMARY_MODEL=gemini-3.6-flash
GEMINI_SUMMARY_FALLBACK_MODELS=gemini-3.6-flash,gemini-3.7-flash,gemini-3.5-flash
GEMINI_TRANSCRIBE_MODEL=gemini-3.5-transcribe
GEMINI_TRANSCRIBE_FALLBACK_MODELS=gemini-3.5-transcribe,gemini-3.6-flash,gemini-3.7-flash,gemini-3.5-flash
AI_DAILY_INTERACTIVE_CALLS=0
```
(`0` = no daily interactive cap; set a positive integer for a soft spend guard. Missing key → `AI_NOT_CONFIGURED` / controlled failures, not crashes.)

### Google OAuth / Calendar / Drive
```
APP_URL=https://api-staging.talimi.co
FRONTEND_URL=https://staging.talimi.co
GOOGLE_CLIENT_ID=
GOOGLE_CLIENT_SECRET=
GOOGLE_REDIRECT_URI=https://api-staging.talimi.co/api/v1/auth/google/callback
DRIVE_IMPORT_ENABLED=false
```
Leave `DRIVE_IMPORT_ENABLED=false` until import is intentionally turned on after live Drive browse works.

### SMTP (Laravel mail — password reset fallback + any Mail path)
Client-confirmed non-secret SMTP parameters:
```
MAIL_MAILER=smtp
MAIL_HOST=mail.eazisols.com
MAIL_PORT=587
MAIL_USERNAME=eazisol-talimi
MAIL_PASSWORD=
MAIL_FROM_ADDRESS=mail@eazisols.com
MAIL_FROM_NAME=Talimi
MAIL_SCHEME=
```
Port **587** + empty `MAIL_SCHEME` uses Symfony Mailer SMTP with STARTTLS. Do not use `smtps`/465 unless the host requires it.

**Password reset behaviour:** if `TALIMI_EMAIL_*` (WebXceed CRM) is configured, reset mail goes through CRM; otherwise Laravel `MAIL_*` is used. Rotate any historically exposed WebXceed key before enabling CRM. SMTP alone is enough for the Laravel fallback path when CRM is off:
```
TALIMI_EMAIL_ENABLED=false
```
(or leave CRM key empty so `EmailService::isConfigured()` is false).

### Reverb (realtime)
Server (VPS `.env`):
```
BROADCAST_CONNECTION=reverb
REVERB_APP_ID=
REVERB_APP_KEY=
REVERB_APP_SECRET=
REVERB_HOST=127.0.0.1
REVERB_PORT=8081
REVERB_SERVER_PORT=8081
REVERB_SCHEME=http
REVERB_ALLOWED_ORIGINS=https://staging.talimi.co
```
`Run-Reverb.ps1` binds **127.0.0.1:8081**; public clients use **WSS via IIS** reverse proxy. Installer refuses `REVERB_ALLOWED_ORIGINS=*`.

Vercel (frontend build):
```
VITE_REVERB_APP_KEY=
VITE_REVERB_HOST=api-staging.talimi.co
VITE_REVERB_PORT=443
VITE_REVERB_SCHEME=https
```
Do **not** enable the Windows Reverb scheduled task until `Install-BackgroundServices.ps1 -Enable` is explicitly approved.

## Owner order (staging)

1. Staging security gate / deploy must be acceptable (CPA isolation, Harden/Setup Apply still need owner approval — see SECURITY-GATE). Setting keys does **not** bypass NO-GO.
2. Rotate any credentials that were pasted in chat before writing them to the host.
3. Backup host `backend/.env`, set families above (values only on host).
4. Register Google redirect URI exactly as above; add staging test users on the consent screen.
5. `php artisan config:cache` on the VPS after edits.
6. Enable queue worker only with approval (needed for Gemini lecture pipeline and calendar sync jobs).
7. Smoke each integration separately — do not mark Complete without evidence.

## Production (later)

Separate values and hosts. `production-deploy.yml` stays fail-closed. Never reuse staging secrets.

## Related

- `backend/.env.example` — defaults + name checklist  
- `docs/release/RELEASE.md` — Reverb/queue enable rules  
- `docs/release/ACTIVATION-RUNBOOK.md` — VPS Apply (separate approval)  
- `docs/TALIMI_PROJECT_PROGRESS.md` — status and blockers  

## Google (Batch 11)

Names and placeholders only; never paste secrets into docs, tickets or logs. Live check blocked: `C:\Talimi-Staging` is absent on the dev machine and the security gate is NO-GO, so no `.env` was written and Google was not contacted.

Laravel names (`config/services.php`): `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_REDIRECT_URI` (defaults to `${APP_URL}/api/v1/auth/google/callback`), plus `APP_URL=https://api-staging.talimi.co` and `FRONTEND_URL=<staging SPA origin>`. Keep `DRIVE_IMPORT_ENABLED=false`. After edits run `php artisan config:cache`; app code contains no `env()` calls outside `config/`.

Google Cloud Console checklist:
1. Project: create or select the Talimi staging project.
2. APIs and Services > Library: enable Google Calendar API and Google Drive API.
3. OAuth consent screen: External, app name, support email, authorized domain `talimi.co`, status Testing.
4. Scopes: `openid`, `profile`, `email` (login); `https://www.googleapis.com/auth/calendar.events`; `https://www.googleapis.com/auth/drive.readonly`. Drive is a restricted scope: needs Google verification before public use.
5. Test users: add every staging tester Google account (required while in Testing).
6. Credentials > OAuth client ID > Web application. Authorized redirect URI, exact match: `https://api-staging.talimi.co/api/v1/auth/google/callback`. Authorized JavaScript origins are not needed (server-side flow).
7. Copy the client id and secret to the VPS `.env` only; then `php artisan config:cache`.
8. Verify per `route:list --path=auth/google`: redirect, callback, exchange, signup, confirm-link, drive-url, calendar-url. Without credentials each returns 503 `GOOGLE_NOT_CONFIGURED`.

## Reverb (Batch 11)

Verified against code (names only; values are placeholders, never commit them).

| Where | Variable | Read by |
|---|---|---|
| VPS `.env` | `BROADCAST_CONNECTION=reverb` | `config/broadcasting.php` |
| VPS `.env` | `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET` | `config/broadcasting.php`, `config/reverb.php` |
| VPS `.env` | `REVERB_HOST=127.0.0.1`, `REVERB_PORT=8081`, `REVERB_SCHEME=http` (Laravel publishes to the local Reverb over HTTP) | `config/broadcasting.php`, `config/reverb.php` |
| VPS `.env` | `REVERB_SERVER_HOST=127.0.0.1`, `REVERB_SERVER_PORT=8081` (what `reverb:start` binds) | `config/reverb.php` |
| VPS `.env` | `REVERB_ALLOWED_ORIGINS=https://staging.talimi.co` | `config/reverb.php` |
| Vercel | `VITE_REVERB_APP_KEY` (public key only), `VITE_REVERB_HOST=api-staging.talimi.co`, `VITE_REVERB_PORT=443`, `VITE_REVERB_SCHEME=https` | `frontend/src/lib/realtime.ts` |
| Vercel | `VITE_API_BASE_URL` (used for the `/broadcasting/auth` URL) | `frontend/src/lib/api.ts` |

- `VITE_*` values are baked into the bundle at build time: after changing any of them, **redeploy** the Vercel project.
- After editing the VPS `.env`, run `php artisan config:cache` (no `env()` calls exist outside `config/`).
- Private channels authorize via `POST /api/v1/broadcasting/auth` (`auth:sanctum` + `active`, Bearer token header from the SPA). Channels: `conversation.{id}` (student or mentor of the conversation) and `user.{id}` (that user only); events `message.sent` and `notification.created`.
- Events use `ShouldBroadcastNow`: delivery does not depend on the queue worker. The worker is still needed for Gemini/calendar jobs. A broadcast failure is caught and reported; the message is saved and clients fall back to polling.
- IIS (describe only, not applied here): the public host `api-staging.talimi.co` must proxy WebSocket upgrades on `/app` (and the `/apps` publish path is NOT exposed publicly) to `127.0.0.1:8081`, with the WebSocket module / ARR WebSocket pass-through enabled and TLS terminated on 443.
- Processes: `deploy/windows/Run-Reverb.ps1` (Reverb, localhost:8081), `Run-QueueWorker.ps1`, `Run-Scheduler.ps1`, installed by `Install-BackgroundServices.ps1`.
- **Do NOT activate these service tasks (no `-Enable`) until the security gate passes.** Until then the app works through polling (no Vercel key => `getRealtimeConnection()` returns null, status `unavailable`).
- Test: `php artisan test tests/Feature/B11ReverbConfigTest.php tests/Feature/B7RealtimeChannelAuthTest.php`.

## Gemini (Batch 11)

Names and placeholders only; never paste a key into docs, tickets or logs. Live check blocked: no live key, `C:\Talimi-Staging` is absent on the dev machine and the security gate is NO-GO, so no `.env` was written and Google was not contacted. Verified with `Http::fake` only (`tests/Feature/B11GeminiWiringTest.php`).

Names (`config/services.php`): `SUMMARY_MODEL=gemini`, `GEMINI_API_KEY`, `GEMINI_BASE_URL`, `GEMINI_GENERATE_TIMEOUT`, `GEMINI_SUMMARY_MODEL`, `GEMINI_SUMMARY_FALLBACK_MODELS`, `GEMINI_TRANSCRIBE_MODEL`, `GEMINI_TRANSCRIBE_FALLBACK_MODELS`, `GEMINI_FILE_POLL_ATTEMPTS`, `GEMINI_FILE_POLL_SECONDS`; `AI_DAILY_INTERACTIVE_CALLS` (keep `0` = off until the client approves a number); `ASSISTANT_PERSONAL_CONTEXT`, `ASSISTANT_WELLBEING_ENABLED` (keep `false`). OpenAI stays optional and off (`OPENAI_API_KEY` empty).

Steps for the owner:
1. Create the key in Google AI Studio (https://aistudio.google.com/apikey) under the staging project. In Google Cloud set a billing budget with alerts and, in AI Studio / the Gemini API quota page, a spend cap and per-day request quota. The app has no spend limit of its own (see below).
2. Confirm the default model ids (`gemini-3.6-flash`, `gemini-3.7-flash`, `gemini-3.5-flash`, `gemini-3.5-transcribe`) are available to that key in AI Studio. If not, change only the `GEMINI_*MODEL*` values; no code change.
3. On the staging backend host edit `C:\Talimi-Staging\...\backend\.env` (host-only, untracked; deploys never touch it): `SUMMARY_MODEL=gemini`, `GEMINI_API_KEY=<paste on host>`.
4. From the backend folder: `php artisan config:clear` then `php artisan config:cache`.
5. Restart the queue worker so it reloads config: `php artisan queue:restart` (the supervised worker relaunches). A worker started before the edit keeps the old (empty) key.
6. Smoke test with an approved staging student account only: upload a short (under 1 minute) non-sensitive audio, wait for Ready (summary + flashcards), then one Ask AI, one quiz (5 questions), one glossary, one assistant chat. Check `ai_requests` has rows and `storage/logs` has no `Gemini ... failed`. Expected without key: 503 `AI_NOT_CONFIGURED` and a failed lecture reading "AI provider not configured. Please contact support."
7. Do not mark Complete without that evidence. Rollback: clear `GEMINI_API_KEY`, repeat steps 4-5.

## SMTP (Batch 11)

**Port 587 STARTTLS (verified in `vendor/laravel/framework/src/Illuminate/Mail/MailManager.php::createSmtpTransport` and `vendor/symfony/mailer/Transport/Smtp/EsmtpTransportFactory.php`):** with no scheme, Laravel picks `smtp` (or `smtps` only when the port is 465). Scheme `smtp` connects in clear text and Symfony `auto_tls` upgrades with STARTTLS when the server offers it; `smtps` is implicit TLS (465). So for 587 leave `MAIL_SCHEME` **empty/unset**. `MAIL_ENCRYPTION` is not read by this Laravel version; do not set it, and do not set `MAIL_SCHEME=smtps`.

Variables (names; the password is server-only):
```
MAIL_MAILER=smtp
MAIL_SCHEME=
MAIL_HOST=mail.eazisols.com
MAIL_PORT=587
MAIL_USERNAME=eazisol-talimi
MAIL_PASSWORD=<set on the server only>
MAIL_TIMEOUT=15
MAIL_FROM_ADDRESS=mail@eazisols.com
MAIL_FROM_NAME=Talimi
TALIMI_EMAIL_ENABLED=false
```

What SMTP carries: only the password-reset mail (`User::sendPasswordResetNotification`, Laravel notification, sent synchronously) while the WebXceed CRM channel is off. All other emails (`SendNotificationEmailJob`, `talimi:test-email`) go through the CRM channel and are NOT sent while `TALIMI_EMAIL_ENABLED=false`. A transport failure is caught: forgot-password returns the same `Reset link sent` response and only the exception class is logged.

Staging steps (owner, on the backend host after the security gate passes):
1. Put the variables above in the staging backend `.env` (host-only, e.g. `C:\Talimi-Staging\...\backend\.env`; never committed).
2. `php artisan config:clear` then `php artisan config:cache`.
3. Restart the queue worker so it reloads config (`php artisan queue:restart`, or restart the scheduled task/service).
4. Safe test: on the staging site use Forgot password with an owner-controlled mailbox that has a staging account; check the mail arrives from `Talimi <mail@eazisols.com>`. If nothing arrives, look in `storage/logs` for `Password reset email was not delivered` (shows the exception class only), then check host, port 587 outbound access and the credentials.
5. **The SMTP password previously shared in chat must be rotated before live use**; enter only the new value on the server.

Tests: `php artisan test tests/Feature/B11SmtpMailTest.php`.
### Gemini reliability behaviour (Batch 11 follow-up)

- Outage bound: a 429/5xx/timeout re-queues the lecture every 5 minutes at most `AI_PROVIDER_OUTAGE_MAX_RESCHEDULES` times (default 6, about 30 minutes; each re-queue also has the job's own 3 attempts). After that the lecture fails with "AI provider stayed unavailable" or "AI provider could not be reached" and the student retries by hand.
- Daily quota: a 429 whose body has `error.status = RESOURCE_EXHAUSTED` and a QuotaFailure `quotaId` containing `PerDay` is NOT retried automatically. The lecture fails with "AI daily quota reached. Please retry later." (frontend key `quota_exhausted`); raise the quota in Google or retry after it resets. Any other 429 (per-minute, bare, unparseable) is treated as temporary but still bounded. Only this documented structure is used; if Google changes it, such failures fall back to the bounded temporary path.
- Audio upload reuse: after a temporary or quota failure the Files API reference is cached for 40 hours (cache store, no audio) and reused on retry if Google still reports it ACTIVE; otherwise a fresh upload happens. A permanent failure or success deletes the file. Uploads also expire at Google after 48 hours.
- Transcription fallback: `GEMINI_TRANSCRIBE_ALLOW_GENERAL_FALLBACK` defaults to false. With false, a failing transcribe model only falls back to other transcribe-type ids; the lecture fails with a clear reason instead of silently moving to a general model. With true, the general models in `GEMINI_TRANSCRIBE_FALLBACK_MODELS` are used and bill per token (about 32 tokens per audio second), which can cost more than the transcription model. Summary, quiz, glossary and Ask AI fallbacks (`GEMINI_SUMMARY_FALLBACK_MODELS`) are unchanged.
- Model id check (read-only, no generation, no cost): `php artisan gemini:check-models` lists the configured ids offline. On the approved staging host, after the key is set, run `php artisan gemini:check-models --live`; it calls Google's models list and prints OK, MISSING or UNLISTED per id (dedicated transcribe models may be UNLISTED because they use another API; confirm those in AI Studio). It refuses to run `--live` without a key and never prints the key. Exit code is non-zero if any non-transcribe id is MISSING.
- Offline procedure if the command cannot run: open https://ai.google.dev/gemini-api/docs/models with the staging project and compare each id from `gemini:check-models` by eye.
