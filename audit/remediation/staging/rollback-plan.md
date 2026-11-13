# Staging rollback plan (NOT EXECUTED)

Decision rule: if the smoke script or a blocking acceptance scenario fails after `migrate`, first try to fix forward (config/env). Roll back the application only when the failure is in code; roll back the database only when data is wrong, and only from the pre-deploy backup.

## 1. Application rollback
```bash
php artisan down --retry=60
git checkout <previous commit from ~/backups/<date>/previous-commit.txt>
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
php artisan config:cache && php artisan route:cache && php artisan event:cache
php artisan queue:restart
php artisan up
```
The five pending migrations are additive (nullable columns plus indexes), so the pre-deploy code still runs on the new schema, with ONE caveat: the pre-deploy code never writes `slot_lock`, so bookings it creates have `slot_lock = NULL` and the database no longer enforces one live booking per slot (the old unique index was dropped). Application checks still run, but the database-level double-booking guard is off until the new code is back. For a short rollback window that is acceptable; for a longer one run the database rollback in section 3 (`migrate:rollback --step=5`), which restores the old index when the data allows.

## 2. Queue / worker rollback
1. `php artisan queue:restart` (workers exit after the current job and Supervisor restarts them on the rolled-back code).
2. Jobs already in the `jobs` table were serialized by the new code. Classes did not change shape in batch 5, so old workers can process them. If in doubt: `php artisan queue:failed`, then `php artisan queue:retry all` after rollback, or `php artisan queue:flush` only for jobs you accept losing (lectures can be retried by the user).
3. A lecture left in `transcribing`/`summarizing` by a killed worker becomes retryable after 1800 s of heartbeat silence (`POST /lectures/{id}/retry`).
4. To pause intake without losing jobs: stop the daemon in Forge; jobs remain queued.

## 3. Migration rollback specifics

`php artisan migrate:rollback --step=5 --force` reverses the five pending migrations. Two caveats: the `lectures.course_id` migration's `down()` is a deliberate no-op (lectures stay unassignable-safe), and rolling back `add_bio_to_users_table` DROPS the `users.bio` column and every bio users saved since the deploy, so prefer an application-only rollback once real users exist. Behaviour proven on a disposable SQLite copy of the dev DB (rows kept, re-migrate works) and in `B5InfraMigrationRerunTest`; MySQL is UNVERIFIED.

| Migration | `down()` | Data effect |
|---|---|---|
| `..._150000_add_google_email_to_users_table` | drops `users.google_email` | loses only the stored Google account email (re-captured at next Google connect) |
| `..._140000_add_target_ref_to_forum_reports_table` | drops the index and `target_ref` | loses community-group report references (rows kept; those reports lose their group id) |
| `..._130000_add_slot_lock_to_mentor_sessions` | drops `mentor_live_slot_unique` and `slot_lock`; **restores the old `mentor_slot_unique` only if no two rows share `(mentor_profile_id, scheduled_at)`** | no rows lost |

IMPORTANT, slot_lock: before batch 5 the `down()` never restored the old unique index, and `up()` then failed with "drop index" on a re-run. Fixed in batch 5: `up()` is idempotent and `down()` restores the old index when the data allows. Once a cancelled slot has been re-booked, two rows share the slot, so the old index CANNOT be recreated; `down()` then leaves the plain index only and logs nothing. That is correct and safe: the application rollback in section 1 does not need the old index.

Safe manual procedure on MySQL if you must return to the pre-deploy schema exactly:
1. Application in maintenance mode, workers stopped.
2. Backup first (section 4).
3. `php artisan migrate:rollback --step=5 --force` (read the two caveats in section 3 first: bio data is dropped).
4. Check: `SHOW INDEX FROM mentor_sessions;`. If `mentor_slot_unique` is missing, find why: `SELECT mentor_profile_id, scheduled_at, COUNT(*) FROM mentor_sessions GROUP BY 1,2 HAVING COUNT(*)>1;`. Either leave it (recommended; old code works) or resolve the duplicates manually with the owner (e.g. keep both rows, but shift nothing) before `ALTER TABLE mentor_sessions ADD UNIQUE mentor_slot_unique (mentor_profile_id, scheduled_at);`. Never delete bookings to make the index fit without owner approval.
5. Do not run `migrate:fresh`, `migrate:reset` or `db:wipe` on staging data.

## 4. Data backup and restore
Backup (from `deployment-instructions.md` step 1): compressed `mysqldump --single-transaction` plus a tarball of `storage/app` (private user files: lectures, books, avatars, certificates) plus the `.env`.

Restore to the same host:
```bash
php artisan down
gunzip -c ~/backups/<date>/talimi-pre-deploy.sql.gz | mysql -h <host> -u <user> -p <database>   # overwrites current data: owner approval required
tar xzf ~/backups/<date>/storage-app.tgz -C /home/forge/<site>
php artisan up
```
Rehearse the restore once into a scratch schema (`CREATE DATABASE talimi_restore_test`) and run `php artisan migrate:status` against it before relying on it. Note: restoring the database after users created data post-deploy loses that data; prefer the application-only rollback.

## 5. Config rollback
`cp ~/backups/<date>/env.backup .env && php artisan config:cache && php artisan queue:restart`.
