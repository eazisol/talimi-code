# MySQL 8.4 verification of the 2026-11-27 release (disposable database)

Date 2026-11-27. Server: `mysql:8.4` Docker image, container `talimi-verify-mysql`, bound to `127.0.0.1:3307` only, random root
password, databases named `talimi_verify_*` only. The real database, CPA, staging, production, the Scheduler and payments were not touched.
Nothing was committed, pushed or deployed. Server version reported: **8.4.13**.

## Commands
```
docker run -d --name talimi-verify-mysql -e MYSQL_ROOT_PASSWORD=<random> -p 127.0.0.1:3307:3306 mysql:8.4
MYSQL_DOCKER=talimi-verify-mysql MYSQL_HOST=127.0.0.1 MYSQL_PORT=3307 MYSQL_ADMIN_USER=root MYSQL_ADMIN_PASSWORD=<random> KEEP=1 bash deploy/scripts/mysql-verify.sh
MYSQL_HOST=127.0.0.1 MYSQL_PORT=3307 MYSQL_DATABASE=<talimi_verify_up_...> MYSQL_USER=root MYSQL_PASSWORD=<random> node deploy/scripts/mysql-concurrency.mjs --n 8
DB_CONNECTION=mysql ... php artisan test        # whole backend suite against a scratch MySQL database
```

## Results (final run)
| Check | Result |
|---|---|
| `mysql-verify.sh` | **RESULT: 21 passed, 0 failed** |
| Fresh migrate | 82 migrations recorded, nothing pending |
| Baseline (63 tracked, `git archive HEAD`) + legacy data | seeded: 3 users (active/suspended/mentor, one with a typed phone), course, lecture, conversation, message |
| Backup as the deployer takes it | complete (`Dump completed`), not suspiciously small |
| Upgrade 63 -> 82 | exactly 19 applied, 0 pending; legacy rows, statuses and phone number unchanged; `users.status` is `varchar` |
| New objects | `lecture_quota_slots` (+ UNIQUE key), `chat_offers`, `chat_offer_events`, `phone_verifications`, `whatsapp_group_participants`, `whatsapp_match_reviews`, `cache_locks` present |
| Selective rollback of the last 5 | new tables gone; `deactivated` mapped back to `suspended`; legacy data intact; the first 14 new migrations kept |
| Re-apply | nothing pending |
| Full rollback of **all 19 new** migrations, twice (rollback -> re-apply -> rollback -> re-apply) | 19 rolled back each time without error; users=3 and lectures=1 preserved; re-apply nothing pending |
| `mysql-concurrency.mjs` (8 real PHP processes, one instant) | **ALL 4 PASSED** |
| A weekly quota, real `LectureIntake::create` | 1 success, 7 clean `QUOTA_EXCEEDED` refusals, 3 slots, 3 lectures |
| B cache lock (Drive import) | exactly 1 winner |
| C same booking slot, 8 different students | exactly 1 session, 7 clean validation refusals |
| D same offer accepted 8 times at once | 8 harmless repeats, still 1 session |
| Backend suite on MySQL 8.4 (after the fixes) | **1276 passed, 8217 assertions, 0 failed** (first run before the test-side fixes: 1271 / 5 failed) |

## Genuine MySQL-only defects found and fixed
1. **Migration `2026_11_27_100001` could not be rolled back** (error 1553 "needed in a foreign key constraint"): MySQL drops a foreign key's own index when a composite index starting with the same column exists, so dropping `lectures(user_id, audio_sha256)` broke the `user_id` foreign key. `down()` now creates a plain `lectures_user_id_index` first (only if absent, so rollback -> re-apply -> rollback works; error 1061 otherwise).
2. **Simultaneous uploads on the last weekly slot produced `DeadlockException` instead of the clean "allowance used" answer** (6 of 8 losers, reproduced in 2 of 2 runs without the fix; a user would have seen a server error). `LectureIntake::create` now runs its transaction with 3 attempts (Laravel retries deadlocks) and removes the file a rolled-back attempt had stored. A/B proof: without the retry 2/2 runs showed deadlocks; with it 0 and all losers got the clean refusal.

## Test-suite differences between SQLite and MySQL (test-side only, no application defect)
* `Phase1ApiGapsTest::test_profile_update_accepts_notification_preferences` compared a JSON column with `assertSame`; MySQL returns JSON keys in its own order. Now `assertEquals`.
* Four `IntegrationManagementTest` cases failed on MySQL only: with a persistent database the tables exist at boot, so the integration service snapshots the environment baseline before a test sets its `config()`. `IntegrationTestCase::setUp` now resets that baseline. Production behaviour (baseline = environment at boot) is unchanged.

## Pre-existing, not changed
The old tracked migration `2026_11_06_140000_add_target_ref_to_forum_reports_table` fails on MySQL when rolled back (1553). It is already deployed and must never be rolled back; the rollback ladder in the release plan stops above it.

## Not covered
Production-size data volumes and timings, the IIS/PHP-FPM process model of the staging server, MySQL on the staging host itself (this was a Linux container), and real HTTP concurrency through the web server.
