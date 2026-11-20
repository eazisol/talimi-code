# Manual staging release (isolated Windows staging server)

Status: **prepared, NOT deployed.** CI/CD is paused. Nothing here may run on a host where Talimi can reach the CPA application
(`docs/release/SECURITY-GATE.md` verdict is NO-GO until that is resolved). This file contains no secret values.

## 1. The package

Built on the development PC from the working tree (base commit in `meta.json`), outside the repository:
`C:\Eazisols\talimi-release-20261120\` (files are read-only; never edit them, build a new folder instead).

| File | Content |
|---|---|
| `backend.zip` | Laravel app with production-only Composer dependencies (`--no-dev --optimize-autoloader --no-scripts`). Excludes `.env`, `.env.*` (keeps `.env.example`), `storage/` content, `tests/`, local SQLite files, `public/web.config`, logs |
| `frontend-source.zip` | Frontend source for the Vercel build (no `node_modules`, no `.env*` except `.env.example`). The bundle bakes in `VITE_*` values, so it must be built with the owner's real staging values (section 5) |
| `migrations.txt` | Names of all migration files in this version (63). Compare with the staging `migrations` table; only the difference is pending |
| `meta.json` | Base commit, build time, SHA-256 of both zips |
| `SHA256SUMS.txt` | Checksums. Verify before use: `sha256sum -c SHA256SUMS.txt` or `Get-FileHash -Algorithm SHA256` |

## 2. Prerequisites (all must be true before step 3)

1. The staging host is isolated from CPA, or the CPA owner has fixed the ACL exposure, and the admin has recorded this in `SECURITY-GATE.md`.
2. Rotated credentials exist (Gemini, Google OAuth client, SMTP password, Reverb app secret, Vercel token). Any secret ever pasted in chat is rotated first.
3. A verified backup exists (section 3) and the rollback steps (section 6) are readable by the person deploying.
4. PHP 8.3 with the extensions in `composer.json`, a Talimi-only PHP temp folder (`docs/release/IIS-PHP-TEMP.md`), MySQL 8 for staging.

## 3. Backup (before anything changes)

1. Put the site in maintenance mode: `php artisan down` (from the current release folder).
2. Database: `mysqldump --single-transaction --routines --triggers <staging db> > backup-<date>.sql` with credentials from a temporary defaults file (not the command line). Confirm the file ends with "Dump completed".
3. Files: copy `C:\Talimi-Staging\backend` (code), `storage\app` (uploads) and the current `.env` to a dated backup folder. Record the checksum.
4. Optionally prove the dump restores into a throw-away `talimi_drill_*` database (`docs/release/RESTORE-DRILL.md`).

## 4. Backend deployment

1. Verify checksums of `backend.zip`.
2. Extract to a NEW folder (for example `C:\Talimi-Staging\releases\<date>`), never over the live folder.
3. Copy the existing `.env` into it. Do not overwrite uploads: `storage\app` stays the live one (junction or copy as in the current layout; do not touch the `public\storage` link).
4. Set the new variables (section 5) in that `.env`. Never print the `.env`.
5. `php artisan package:discover --ansi`
6. Review pending migrations: compare `migrations.txt` with the `migrations` table. Pending ones in this version are additive (new tables/columns, including `assistant_preferences.reminders_enabled`, planner tables). Run `php artisan migrate --pretend` and read it, then only after the backup is verified: `php artisan migrate --force`.
7. `php artisan config:clear; php artisan config:cache; php artisan route:cache; php artisan view:cache`
8. Switch the site to the new folder, `php artisan up`, recycle ONLY the Talimi pool.
9. Smoke: `GET /up` and `GET /api/v1/plans` return 200; log in with a staging account.
10. Restart the queue worker so it reloads the config: `php artisan queue:restart` (or restart the worker service). Do not enable worker/scheduler/Reverb tasks until the security gate allows it.

## 5. Configuration checklist (names only, values on the host)

Full steps per provider: `docs/release/CONFIGURATION-AFTER-STAGING.md` (sections Google, Gemini, SMTP, Reverb, Batch 11).

| Provider | Backend `.env` | Vercel (staging project) |
|---|---|---|
| App | `APP_ENV=staging`, `APP_DEBUG=false`, `APP_URL=https://api-staging.talimi.co`, `FRONTEND_URL=https://staging.talimi.co` | `VITE_API_BASE_URL` |
| Google | `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_REDIRECT_URI=https://api-staging.talimi.co/api/v1/auth/google/callback`; Console: redirect URI, consent screen, test users, scopes `openid profile email`, `calendar.events`, `drive.readonly` | - |
| Drive import | `DRIVE_IMPORT_ENABLED=false` (stays off) | - |
| Gemini | `SUMMARY_MODEL=gemini`, `GEMINI_API_KEY`, `GEMINI_*` model ids (confirm with `php artisan gemini:check-models --live` on the host), `AI_PROVIDER_OUTAGE_MAX_RESCHEDULES`, `GEMINI_TRANSCRIBE_ALLOW_GENERAL_FALLBACK=false`; spend cap and quota set by the owner in Google | - |
| Wellbeing | `ASSISTANT_WELLBEING_ENABLED=false` (stays off) | - |
| SMTP | `MAIL_MAILER=smtp`, `MAIL_HOST=mail.eazisols.com`, `MAIL_PORT=587`, `MAIL_USERNAME=eazisol-talimi`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS=mail@eazisols.com`, `MAIL_FROM_NAME=Talimi`, `MAIL_SCHEME` EMPTY (587 uses STARTTLS), `TALIMI_EMAIL_ENABLED=false` | - |
| Reverb | `BROADCAST_CONNECTION=reverb`, `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET`, `REVERB_HOST=127.0.0.1`, `REVERB_PORT=8081`, `REVERB_SCHEME=http`, `REVERB_SERVER_HOST`, `REVERB_SERVER_PORT`, `REVERB_ALLOWED_ORIGINS=https://staging.talimi.co` | `VITE_REVERB_APP_KEY`, `VITE_REVERB_HOST=api-staging.talimi.co`, `VITE_REVERB_PORT=443`, `VITE_REVERB_SCHEME=https` (redeploy after changing) |

## 6. Rollback

1. Code: switch the site back to the previous release folder, recycle the Talimi pool, `php artisan config:cache`.
2. Database: migrations in this version are additive, so the previous code runs against the new schema. Restore the dump only if data was damaged, with an explicit decision (it loses data written since the backup).
3. Frontend: promote the previous Vercel deployment.

## 7. Frontend (Vercel staging)

Build `frontend-source.zip` in the staging Vercel project (`NITRO_PRESET=vercel npm run build`, `npm ci`) with the variables above, or `vercel build` followed by `vercel deploy --prebuilt` using a token held by the owner. Do not use Git deploys. Production is not touched.

## 8. After deployment

Run the live verification journeys from the progress document one provider at a time, recording PASS / FAIL / BLOCKED with evidence. No integration is marked Complete before its real end-to-end behaviour is verified.
