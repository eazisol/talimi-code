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
