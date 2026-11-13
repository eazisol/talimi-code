# External blockers (genuine, outside the codebase)

| # | Blocker | Owner | What it unblocks |
|---|---|---|---|
| 1 | **Rotate the WebXceed CRM API key.** A 32-hex value was committed in earlier history (AUD-P1-002); it is removed from active files but remains in git history. Treat it as burnt. | Owner / WebXceed account holder | CRM email (S3); closes AUD-P1-002 |
| 2 | **Staging MySQL 8 server and credentials** (utf8mb4, time_zone UTC). No MySQL was available in any batch, so all MySQL behaviour is UNVERIFIED (slot_lock migration and backfill, unique+NULL semantics, concurrent booking, `Schema::hasIndex`). | Ops | Running the three pending migrations safely; scenario S6 |
| 3 | **Forge (or equivalent) access** for the staging site: environment file, queue daemon, scheduler cron, Reverb daemon, PHP/nginx limits, Supervisor `stopwaitsecs`. | Ops / Owner | Everything in `deployment-instructions.md` |
| 4 | **DNS and TLS** for `<spa-host>`, `<api-host>` and the Reverb host (wss). | Owner / DNS admin | HTTPS, HSTS, secure cookies, Reverb over 443, OAuth redirect URIs |
| 5 | **Transactional mail transport for password reset** (SMTP or provider credentials plus a verified sender domain). Reset mail uses Laravel Mail, not the CRM, so `MAIL_MAILER=log` means no real reset emails. | Owner | Real password reset (S3 step 4) |
| 6 | **Google Cloud staging project**: OAuth Web client, consent screen, test users, Calendar and Drive APIs enabled. | Owner (Google Cloud admin) | S1 |
| 7 | **Gemini API key** (and OpenAI key only if that provider is chosen) with a spend cap and approval to spend. | Owner | S2, real transcription and summaries |
| 8 | **Reverb app credentials** (`REVERB_APP_ID/KEY/SECRET`) generated for staging. | Ops | Realtime chat and notifications |
| 9 | **Mobile signing**: Android keystore, Apple developer account and a macOS host for iOS; store listing accounts. | Owner | S4 on device, store builds |
| 10 | **Hosting target for the SPA** (Lovable, Cloudflare/Nitro or other) and the CI/build environment variables. | Owner | Frontend deployment |

Not blockers but decisions the client must make (see release notes): account deletion semantics, monthly free-plan minutes, Ask AI policy/budget, who may start a chat, LECTURE_RESCUE_QUEUED_AFTER, token-in-localStorage vs cookies.
