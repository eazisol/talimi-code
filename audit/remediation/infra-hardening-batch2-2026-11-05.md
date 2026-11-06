# Infrastructure Hardening, Batch 2 (Agent I)

Audit IDs: AUD-P1-005 (lecture job vs queue/worker timeout), AUD-P2-004 (Reverb origins).
Input: `audit/remediation/infra-verification-2026-11-05.md` (Agent F, read-only review, diffs D1-D8).
Worktree: `C:\Eazisols\talimi-wt2\i`. Not committed. No network, production, composer or real-DB access.
Test suite: 413/413 before, **426/426 after** (13 new tests, 1696 assertions).

## 1. Changes

| # | File | Change | Evidence |
|---|------|--------|----------|
| C1 | `backend/config/queue.php` | `redis` and `beanstalkd` `retry_after` default 90 -> 2000 (still `REDIS_QUEUE_RETRY_AFTER` / `BEANSTALKD_QUEUE_RETRY_AFTER` overridable). Comment on `sqs`: set the AWS VisibilityTimeout above 1800s if SQS is ever used | `ProcessLectureJob::$timeout = 1800`. With 90s, a running lecture job is redelivered to a second worker after 90s. The default `database` connection already used 2000 |
| C2 | `backend/app/Jobs/ProcessLectureJob.php` | `public bool $failOnTimeout = true;` and `failed()` stores a readable reason for `TimeoutExceededException` (`TIMEOUT_FAILURE_REASON`) instead of "App\Jobs\ProcessLectureJob has timed out." | See section 2 |
| C3 | `backend/config/reverb.php` | `allowed_origins` reads `REVERB_ALLOWED_ORIGINS` (comma-separated hostnames, trimmed, empty entries dropped). Default `*` (unchanged behaviour). A blank value falls back to `*` rather than locking out every client | Reverb matches `parse_url(Origin, HOST)` against each entry with `Str::is` (`vendor/laravel/reverb/src/Protocols/Pusher/Server.php:190-207`), so entries are hostnames and `*.talimi.co` works |
| C4 | `backend/.env.example` | `REVERB_PORT=8080` -> `8081`, added `REVERB_SERVER_PORT=8081` and `REVERB_ALLOWED_ORIGINS=*`, plus comments. Comment on the queue `retry_after` rule | 8081 is the intended local port: root `.env.example:10` `VITE_REVERB_PORT=8081`; `audit/remediation/local-run-verification.md:43,256` `reverb:start --port=8081`; `src/lib/realtime.ts` dev default 8081; `FRONTEND_URL=http://localhost:8080` (Vite) collides with 8080. Without `REVERB_SERVER_PORT`, `config/reverb.php:11` binds 8080 |
| T1 | `backend/tests/Feature/QueueAndRealtimeConfigTest.php` (new, 7 tests) | Every connection with `retry_after` must exceed the longest `$timeout` of any class in `app/Jobs` (read by reflection). Defaults 2000 and env overrides work. `failOnTimeout` is on. Reverb origins: default `*`, env parsing, blank fallback | |
| T2 | `backend/tests/Feature/LectureFailureRecoveryTest.php` (new, 6 tests) | Pushes the real job to the `database` queue, reserves it, then calls the worker's own `markJobAsFailedIfItShouldFailOnTimeout` (what the SIGALRM handler runs). Asserts: lecture `Failed` with the readable reason, `processingState()=failed`, job removed from `jobs` (no redelivery), owner notified; `POST /lectures/{id}/retry` is accepted immediately and the retried job completes; a stale redelivery of an in-flight lecture makes no AI call; a transient exception is picked up by attempt 2; final failure is retryable; `uploads_used` stays 1 throughout | All AI calls are Mockery mocks. Verified the T2 timeout tests and the T1 `failOnTimeout` test fail when `$failOnTimeout` is set back to false |

Quota/usage: `uploads_used` is incremented only in `LectureIntake::store` (`app/Services/LectureIntake.php:192-195`). `ProcessLectureJob`, `failed()`, `LectureRetry::retry` and the controller rescue paths never touch `UsageCounter`, so failure, timeout and retries cannot double-charge. T2 asserts this.

## 2. Lecture behaviour on timeout / exception / final failure

Code read: `ProcessLectureJob::handle`, `failed`, `claimLectureForProcessing` (claims only `Uploaded|Queued`, or `Failed` when `attempts() > 1`); `LectureRetry` (refuses in-flight lectures until `isStalled`, i.e. no heartbeat for `Lecture::HEARTBEAT_TIMEOUT_SECONDS = 1800`); `Lecture::processingState`; `routes/console.php` (no scheduled stall sweeper: only `calendar:sync` and `lectures:prune-uploads`); `vendor/.../Queue/Worker.php:302-330,760-783`; `Jobs/Job.php` `fail()`.

| Case | Before | After |
|------|--------|-------|
| (a) Timeout (1800s, Linux with pcntl) | Worker kills the attempt. Attempts 1-2: job not failed, stays reserved until `retry_after` and is redelivered. Next attempt sees `Transcribing`, logs "processing already started" and returns, which deletes the job. Lecture stuck in `Transcribing` with no notification. UI shows `stalled` only once the heartbeat is 1800s old; then the user/admin must press retry | Worker calls `$job->fail(TimeoutExceededException)`. Laravel rolls back any open DB transaction on the failed-jobs connection (`Job.php` `shouldRollBackDatabaseTransaction`), deletes the job, and runs `failed()`. `TimeoutExceededException` extends `MaxAttemptsExceededException`, but the lecture is `Transcribing`, not waiting for a provider retry, so it is not rescheduled: lecture -> `Failed`, reason "Processing took too long and was stopped. You can retry this lecture.", `lecture.failed` notification. `LectureRetry` accepts it at once (Failed is not in-flight) |
| (b) Exception in `handle` | `catch (\Throwable)` sets `Failed` + message. `AiRequestFailedException` (non-rate-limit) -> `fail()` at once (no retry). Otherwise rethrown; attempt 2 reclaims a `Failed` lecture (`attempts() > 1`). `AiRateLimitedException` -> `Queued` + provider-retry marker, rescheduled after 300s on the last attempt | Unchanged |
| (c) Final failure (attempts exhausted) | `failed()` -> `Failed`, "Max retries exceeded: ...", notification | Unchanged |

Not fixed by C2 (remaining stuck cases, all still user-visible as `stalled` after 1800s and retryable through `POST /lectures/{id}/retry` or the admin list):
- Worker SIGKILLed (deploy restart with short Supervisor `stopwaitsecs`, OOM, server reboot). `failed()` cannot run. Mitigation is operational (P1 below).
- Rescue path running inside PHP-FPM (see 3.1) killed by `request_terminate_timeout`.
- Windows/no-pcntl: no timeout is enforced at all (local dev only).
An automatic sweeper (scheduled command that fails lectures with a dead heartbeat) would close these, but it changes product behaviour and was not requested; recommended as follow-up.

## 3. Not changed, and why

### 3.1 `dispatchAfterResponse` rescue path (`LectureController::rescueQueuedLectureIfStalled` :134, `rescueStaleProviderRetry` :160)
Assessed, not edited. The rescue exists for the case where a `Queued` lecture has not been picked up after `LECTURE_RESCUE_QUEUED_AFTER` (45s): i.e. probably no worker. Dispatching it back onto the queue would defeat that purpose, and `tests/Feature/LectureProcessingTest.php:37` asserts `assertDispatchedAfterResponse`. Duplicate processing is prevented by the atomic claim (`claimLectureForProcessing`); the original queued job later sees `Transcribing` and skips.
Risks that remain (document/ops):
- The pipeline (up to ~30 min) runs in a PHP-FPM child after the response, with no queue timeout or retries, bounded only by FPM/nginx limits. If killed, the lecture is stuck until the 1800s stall window.
- 45s is short when a single worker is busy with another long lecture: a waiting lecture is then rescued into FPM even though a worker exists.
- Recommendation for production with a healthy worker: set `LECTURE_RESCUE_QUEUED_AFTER=0` (disables the rescue, `LectureController.php:125`) or a value well above normal queue wait (e.g. 900), and rely on the queue. This is a product decision; UNVERIFIED which is preferred.

### 3.2 Explicitly out of scope (document only)
- CORS (`config/cors.php` wildcard `*.lovable.app` / `*.lovableproject.com` with credentials): unchanged; see Agent F D6.
- `APP_DEBUG` / `APP_ENV` defaults: code defaults already safe (`config/app.php` production / false).
- Capacitor `loggingBehavior: "debug"` and beta URL: unchanged.
- Frontend code: unchanged. Root `.env.example` already uses 8081, no edit needed.
- Synchronous AI timeouts (300s per model in interactive endpoints): unchanged; see Agent F item 25.
- SQS VisibilityTimeout is an AWS-side setting; only a config comment was added.

## 4. Production verification checklist (all UNVERIFIED)

Run on the Forge host in the site directory (e.g. `/home/forge/<site>`). Do not print secrets.

| ID | Check | Command / expected |
|----|-------|--------------------|
| P1 | Queue worker daemon | Forge > Server > Daemons (or Queue). Expected command: `php artisan queue:work database --queue=default --timeout=1800 --tries=3 --sleep=3 --max-time=3600`. The job's own `$timeout`/`$tries` take precedence (`Worker::timeoutForJob`), but set them explicitly for clarity. Verify on host: `ps aux \| grep "queue:work"` |
| P2 | Supervisor stop wait | `sudo grep -H stopwaitsecs /etc/supervisor/conf.d/*.conf` -> must be >= 1800 (recommend 1900) so deploy restarts do not SIGKILL a transcription (`failed()` cannot run after SIGKILL) |
| P3 | Effective queue config | `php artisan config:show queue` -> `default .. database`, `connections > database > retry_after .. 2000` (any connection in use must be > 1800). `grep -E '^(QUEUE_CONNECTION\|DB_QUEUE_RETRY_AFTER\|REDIS_QUEUE_RETRY_AFTER\|BEANSTALKD_QUEUE_RETRY_AFTER)=' .env` must not set a value <= 1800 |
| P4 | pcntl available (timeouts enforced) | `php -m \| grep pcntl` (CLI used by the worker) |
| P5 | Config cache refreshed after deploy | `php artisan config:cache` then `php artisan queue:restart` (the worker must reload to pick up `failOnTimeout`, which is stored in each new job payload; jobs queued before deploy keep `failOnTimeout:false`) |
| P6 | Reverb origins | Set `REVERB_ALLOWED_ORIGINS=beta.talimi.co,talimi.co,www.talimi.co` (hostnames only; add `*.talimi.co` or Lovable preview hosts if they must connect; confirm the actual frontend hosts first). Then `php artisan config:show reverb.apps` -> `allowed_origins` lists them; restart the Reverb daemon (`php artisan reverb:restart`). Check: a browser on the frontend host still connects; `curl -i -N -H 'Origin: https://evil.example' -H 'Connection: Upgrade' -H 'Upgrade: websocket' -H 'Sec-WebSocket-Version: 13' -H 'Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==' https://<reverb-host>/app/<key>` should be rejected (Reverb sends a pusher:error 4009 / closes) |
| P7 | Reverb ports | `grep -E '^(REVERB_HOST\|REVERB_PORT\|REVERB_SCHEME\|REVERB_SERVER_PORT)=' .env`. Production behind TLS proxy: `REVERB_PORT=443`, `REVERB_SCHEME=https`, `REVERB_SERVER_PORT` = the internal port the proxy targets (not publicly exposed) |
| P8 | Rescue path | `grep -E '^LECTURE_RESCUE_QUEUED_AFTER=' .env`; decide per 3.1. Also `grep -R "request_terminate_timeout" /etc/php/*/fpm/` |
| P9 | Stuck/failed lectures after rollout | `php artisan queue:failed`; `php artisan tinker --execute="echo App\Models\Lecture::whereIn('status',['transcribing','summarizing'])->where('heartbeat_at','<',now()->subMinutes(30))->count();"` |
| P10 | Scheduler | `crontab -l -u forge \| grep schedule:run` |
