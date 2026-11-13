# Staging deployment instructions (FOR OWNER APPROVAL, NOT EXECUTED)

Status: **NOT EXECUTED.** Prepared 2026-11-10 by batch 5 agent F. Nothing here was run against any server. Every command below must be reviewed and run by the owner (or by Ops with the owner's go-ahead). Replace `<site>` with the Forge site directory, `<api-host>` / `<spa-host>` with the staging hostnames.

Pending migrations (five) on a database that is at HEAD `bb8f8bd` or older (the owner's local database showed only the `books.language` one applied, and none of the five below):

| Migration | Effect |
|---|---|
| `2026_11_06_130000_add_slot_lock_to_mentor_sessions` | adds nullable `slot_lock`, backfills pending/upcoming rows, adds unique `mentor_live_slot_unique (mentor_profile_id, slot_lock)`, drops unique `mentor_slot_unique` |
| `2026_11_06_140000_add_target_ref_to_forum_reports_table` | adds nullable `target_ref`, adds index on `(user_id, target_type, target_id)` |
| `2026_11_06_150000_add_google_email_to_users_table` | adds nullable `users.google_email` |
| `2026_11_10_140000_add_bio_to_users_table` | adds nullable `users.bio` text column (batch 5, profile bio) |
| `2026_11_10_160000_lectures_course_set_null_on_delete` | drops the `lectures.course_id` foreign key (conventional name `lectures_course_id_foreign`), makes the column nullable and re-adds the key as `ON DELETE SET NULL`, so deleting a course keeps its lectures and summaries. No rows change. `down()` is intentionally a no-op. Statically reviewed for MySQL 8 (FK dropped in its own step, `change()` restates the full unsigned bigint definition, the FK-backing index is reused); **UNVERIFIED on a real MySQL server**: after migrating on staging, create a course with a lecture and delete the course. |

(Also pending if the database predates batch 3: `2026_11_05_000001_add_language_to_books_table`.) Check with `php artisan migrate:status`.

## 0. Pre-flight (read-only)

1. Confirm the environment file against `environment-checklist.md`. In particular: `APP_ENV=production`, `APP_DEBUG=false`, `PAYMENTS_WEBHOOK_SECRET` unset, `CORS_ALLOWED_ORIGINS` = staging SPA origin, `REVERB_ALLOWED_ORIGINS` set, `TALIMI_EMAIL_API_KEY` is the rotated key.
2. MySQL checks (UNVERIFIED locally, run on staging):
   ```sql
   SELECT @@version, @@global.time_zone, @@session.time_zone, @@sql_mode;
   SELECT COUNT(*) FROM mentor_sessions;
   -- the backfill relies on the OLD unique index guaranteeing no duplicates; confirm anyway:
   SELECT mentor_profile_id, scheduled_at, COUNT(*) c FROM mentor_sessions GROUP BY 1,2 HAVING c > 1;   -- expect 0 rows
   SHOW INDEX FROM mentor_sessions;   -- expect mentor_slot_unique, plus the plain (mentor_profile_id, scheduled_at) index
   ```
   `time_zone` should be `+00:00`/`UTC`. If it is not, stop and ask: the backfill formats `scheduled_at` as UTC.
3. Disk: `df -h` (backup + logs), PHP: `php -v` (8.3+), `php -m | grep -E "pcntl|pdo_mysql|mbstring|gd|zip"`.

## 1. Backup (mandatory)

```bash
cd /home/forge/<site>
mkdir -p ~/backups/$(date +%F)
mysqldump --single-transaction --routines --triggers -h <host> -u <user> -p <database> | gzip > ~/backups/$(date +%F)/talimi-pre-deploy.sql.gz
tar czf ~/backups/$(date +%F)/storage-app.tgz storage/app
cp .env ~/backups/$(date +%F)/env.backup   # contains secrets: keep permissions 600
git rev-parse HEAD > ~/backups/$(date +%F)/previous-commit.txt
```
Verify the dump is non-empty (`gzip -t` and `ls -lh`). Without a verified backup do not continue.

## 2. Maintenance mode

```bash
php artisan down --retry=60 --secret="<one-time-bypass-token>"
```

## 3. Code

```bash
git fetch origin
git checkout <approved commit or tag>   # record it; do NOT use a force pull
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
```

## 4. Migrate

```bash
php artisan migrate:status          # confirm the pending list matches the table above
php artisan migrate --force
php artisan migrate:status          # all "Ran"
```
Then verify on MySQL:
```sql
SHOW INDEX FROM mentor_sessions;        -- mentor_live_slot_unique present, mentor_slot_unique gone
SELECT status, COUNT(*) total, SUM(slot_lock IS NOT NULL) locked FROM mentor_sessions GROUP BY status;  -- locked only for pending/upcoming
DESCRIBE forum_reports;                  -- target_ref varchar(120) NULL
DESCRIBE users;                          -- google_email varchar(255) NULL
```
Seeding (first deploy of an empty database only): `php artisan db:seed --force` is safe in production since batch 5 (reference data only, no demo accounts; the admin is created only when `ADMIN_SEED_PASSWORD` is set). Prefer targeted: `php artisan db:seed --class=PlanSeeder --force`, `CollegeSeeder`, `ChatbotOptionSeeder`, `AdminSeeder`. Remove `ADMIN_SEED_PASSWORD` from `.env` afterwards and rotate on first login.

## 5. Caches

```bash
php artisan config:cache
php artisan route:cache
php artisan event:cache
php artisan view:cache
php artisan storage:link   # only if the public disk is used (it is not required for user files)
```

## 6. Workers and processes

1. Queue worker restart (picks up new code and `failOnTimeout`; jobs queued before the deploy keep their old payload):
   ```bash
   php artisan queue:restart
   ```
2. Forge daemon (create once; Supervisor `stopwaitsecs` must be >= 1900):
   ```
   php artisan queue:work database --queue=default --timeout=1800 --tries=3 --sleep=3 --max-time=3600
   ```
   Run as the site user, directory `/home/forge/<site>`.
3. Scheduler cron (once per server, every minute), registers `calendar:sync` (15 min) and `lectures:prune-uploads` (hourly):
   ```
   * * * * * cd /home/forge/<site> && php artisan schedule:run >> /dev/null 2>&1
   ```
   Verify: `php artisan schedule:list`.
4. Reverb (only when realtime is wanted) as a second daemon: `php artisan reverb:start --host=0.0.0.0 --port=8081`; the TLS proxy forwards `wss://<reverb-host>/app` to it. After deploys: `php artisan reverb:restart`.
5. Web server limits (see `environment-checklist.md` section D): `client_max_body_size`, `fastcgi_read_timeout >= 330s`, PHP `upload_max_filesize`/`post_max_size`.

## 7. Leave maintenance mode and smoke test

```bash
php artisan up
SMOKE_BASE_URL=https://<spa-host> SMOKE_API_URL=https://<api-host>/api/v1 SMOKE_EXPECT_PRODUCTION=1 SMOKE_CHECK_WEBHOOK=1 node e2e/smoke/staging-smoke.mjs
```
Then follow `smoke-tests.md` and `acceptance-scenarios.md`.

## 8. Frontend build and hosting

```bash
# in CI or a build machine, not on the API host
VITE_API_BASE_URL=https://<api-host>/api/v1 \
VITE_REVERB_APP_KEY=<key> VITE_REVERB_HOST=<reverb-host> VITE_REVERB_PORT=443 VITE_REVERB_SCHEME=https \
npm run build
```
Host the output at `<spa-host>` (Lovable hosting / Cloudflare via the Nitro target in `vite.config.ts`; confirm which with the owner). The build must not contain `api.talimi.co` unless that is intended (the smoke script checks this).

## 9. Capacitor release flavor (proposal only, file NOT changed)

`mobile/capacitor.config.ts` hard-codes `server.url = https://beta.talimi.co/login?talimi_app=1` and `loggingBehavior: "debug"`. Proposed diff (needs owner approval; keeps today's behaviour when no variable is set):

```diff
-const config: CapacitorConfig = {
+const target = process.env.TALIMI_APP_URL ?? "https://beta.talimi.co/login?talimi_app=1"; // staging: https://<spa-host>/login?talimi_app=1
+const host = new URL(target).hostname;
+const isRelease = process.env.TALIMI_RELEASE === "1";
+const config: CapacitorConfig = {
   appId: "co.talimi.mobile",
   appName: "Talimi",
   webDir: "www",
   backgroundColor: "#f7f8f5",
-  loggingBehavior: "debug",
+  loggingBehavior: isRelease ? "none" : "debug",
   server: {
-    url: "https://beta.talimi.co/login?talimi_app=1",
-    cleartext: false,
-    allowNavigation: ["beta.talimi.co", "api.talimi.co"],
+    url: target,
+    cleartext: false,
+    allowNavigation: [host, process.env.TALIMI_API_HOST ?? "api.talimi.co"],
   },
```
Usage: `TALIMI_APP_URL=https://<spa-host>/login?talimi_app=1 TALIMI_API_HOST=<api-host> npm run sync` for a staging build; `TALIMI_RELEASE=1` for store builds. The staging API must list `capacitor://localhost` in CORS (default list already does).

## 10. Post-deploy watch (first 24 h)

`tail -f storage/logs/laravel.log`, `php artisan queue:failed`, `SELECT COUNT(*) FROM jobs;` (should drain), failed-login 429 rates, 5xx in the web log.

**Rollback:** see `rollback-plan.md`.
