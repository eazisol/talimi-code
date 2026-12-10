# MySQL rehearsal: `2026_12_08_100000_create_lecture_transcript_chunks`

Status: **not yet run on MySQL** (no MySQL server on the developer machine; verified on SQLite only). Do this on a **disposable copy**
of the staging database, never on the live staging or production database, and only with owner approval.

What the migration does (additive): creates `lecture_transcript_chunks` (FK `lecture_id` cascade, self-FK `parent_id` nullOnDelete,
unique `(lecture_id,start_ms,duration_ms)`, index `(lecture_id,status)`, `longText transcript`) and adds nullable
`ai_requests.thought_tokens` after `output_tokens`. No existing row is changed. `down()` drops both.

## 1. Make the disposable copy
```bash
mysqldump --single-transaction --routines --no-tablespaces -h <host> -u <user> -p <staging_db> > staging_copy.sql
mysql -h <rehearsal-host> -u <admin> -p -e "CREATE DATABASE talimi_rehearsal CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
mysql -h <rehearsal-host> -u <admin> -p talimi_rehearsal < staging_copy.sql
```
Use a separate server or at least a separate database name. Point a throw-away `.env` at it (`DB_DATABASE=talimi_rehearsal`); do not edit `backend/.env`.

## 2. Pre-checks
```sql
SELECT VERSION();                                              -- note it (needs MySQL 8 / MariaDB 10.6+)
SHOW TABLES LIKE 'lecture_transcript_chunks';                  -- expect empty
SHOW COLUMNS FROM ai_requests LIKE 'thought_tokens';           -- expect empty
SELECT COUNT(*) FROM ai_requests; SELECT COUNT(*) FROM lectures;   -- note the counts
```
```bash
php artisan migrate:status | tail -5                           -- only this migration pending
php artisan migrate --pretend                                  -- review the generated SQL
```

## 3. Run, verify, roll back, run again
```bash
php artisan migrate --force
php artisan migrate:rollback --step=1 --force                  -- must succeed (down() drops the column and the table)
php artisan migrate --force                                    -- must succeed again
```
```sql
SHOW CREATE TABLE lecture_transcript_chunks;                   -- engine InnoDB, utf8mb4, FKs and the unique key present
SHOW COLUMNS FROM ai_requests LIKE 'thought_tokens';           -- int unsigned NULL
SELECT COUNT(*) FROM ai_requests; SELECT COUNT(*) FROM lectures;   -- unchanged
```
Expected: no error, counts unchanged, `thought_tokens` NULL on every old row (never back-filled).

## 4. Concurrency check (the duplicate-processing guarantee relies on an atomic UPDATE)
With a lecture id `L` that exists in the copy, in two MySQL sessions:
```sql
INSERT INTO lecture_transcript_chunks (lecture_id,start_ms,duration_ms,status,created_at,updated_at) VALUES (L,0,900000,'pending',NOW(),NOW());
-- session A and B at the same time:
UPDATE lecture_transcript_chunks SET status='processing', attempts=attempts+1 WHERE id=<id> AND status='pending';  -- exactly one reports 1 row affected
INSERT INTO lecture_transcript_chunks (lecture_id,start_ms,duration_ms,status,created_at,updated_at) VALUES (L,0,900000,'pending',NOW(),NOW()); -- must fail: duplicate key
DELETE FROM lecture_transcript_chunks WHERE lecture_id=L;       -- cleanup
```
Optionally run `php artisan test tests/Feature/ChunkedTranscriptionTest.php` with `DB_CONNECTION=mysql` against the rehearsal database only (the tests use `RefreshDatabase`, which wipes the schema: never against a database you want to keep).

## 5. Decide and clean up
Record: MySQL version, `migrate --pretend` output, the three run results, the concurrency result. Then `DROP DATABASE talimi_rehearsal;`.
Only after this passes and the owner approves is the migration run on live staging (`php artisan migrate --force`, then `config:cache`,
`queue:restart`). Rollback on live: `php artisan migrate:rollback --step=1` (drops only this migration's objects; chunk rows are lost, transcripts already merged into `lectures` are not).
