# Agent F: Infrastructure Verification Report

Scope: AUD-P1-005 (lecture job vs worker timeout), AUD-P2-004 (Reverb origins), AUD-P2-031 (APP_DEBUG), AUD-P2-027 (frontend API fallback), plus related deployment config.
Source read: worktree `C:\Eazisols\talimi-wt\f` (HEAD `be012db`). Read-only. Nothing was modified. No network or production access.
Local `.env` (`C:\Eazisols\Talimi Ai Learning\backend\.env`): only key names and an allowlist of non-secret values were read. Secrets were never printed.
Line numbers refer to the worktree files.

## 1. Summary table

| # | Item | Status | Evidence | Recommended action |
|---|------|--------|----------|--------------------|
| 1 | `ProcessLectureJob` timeout/tries/backoff | VERIFIED-LOCAL | `backend/app/Jobs/ProcessLectureJob.php:30` `$tries = 3`, `:32` `$backoff = 60`, `:40` `$timeout = 1800`. No `$failOnTimeout`, `retryUntil()` or `$maxExceptions` (grep finds none) | Consider `$failOnTimeout = true` (diff D2) |
| 2 | `database` queue `retry_after` (2000) > 1800 | VERIFIED-LOCAL (OK) | `backend/config/queue.php:43` default 2000. `backend/.env.example:39` `DB_QUEUE_RETRY_AFTER=2000`. Local `.env` = 2000. `config:show queue` shows 2000 | Keep it. Confirm on prod |
| 3 | `redis` queue `retry_after` (90) < 1800 | RISK (latent) | `backend/config/queue.php:71` `env('REDIS_QUEUE_RETRY_AFTER', 90)` | Raise default to 2000 (diff D1). Required before any move to Redis/Horizon |
| 4 | `beanstalkd` queue `retry_after` (90) < 1800 | RISK (latent) | `backend/config/queue.php:51` | Same as above (diff D1) |
| 5 | `sqs` visibility timeout | UNVERIFIED (not set in config) | `backend/config/queue.php:56-65` has no `retry_after`. SQS uses the queue's VisibilityTimeout (AWS default 30s) | Only matters if SQS is ever used: set VisibilityTimeout >= 2000 |
| 6 | Default connection | VERIFIED-LOCAL | `config/queue.php:16` default `database`. `backend/.env.example:38` `QUEUE_CONNECTION=database`. Local `.env` = `database` | Confirm on prod |
| 7 | Queue name for lectures | VERIFIED-LOCAL | No `onQueue`/`$queue` in `app/` (grep). Dispatches go to `default` (`config/queue.php:42` `DB_QUEUE` default `default`). Dispatch sites: `LectureIntake.php:199`, `LectureRetry.php:92`, `LectureController.php:190`, `ProcessLectureJob.php` (`dispatchProviderRetry`) | Production worker must listen on `default` (it does unless `--queue=` overrides it) |
| 8 | Lecture rescue runs in the web process (`dispatchAfterResponse`) | RISK (medium) | `LectureController.php:134`, `:160` `ProcessLectureJob::dispatchAfterResponse(...)` | Runs the 30-minute pipeline inside PHP-FPM after the response, with no queue timeout. It is bounded only by FPM `request_terminate_timeout`/nginx. The atomic claim (`ProcessLectureJob.php` `claimLectureForProcessing`) stops it from running twice. Check FPM limits on prod |
| 9 | Worst-case lecture runtime can exceed 1800s | RISK (low-medium) | Gemini path: upload `Http::timeout(900)` (`GeminiService.php:675`) + poll 180x5s = 900s (`.env.example:103-104`, `GeminiService.php` `awaitActiveFile`) + transcribe 900s per model (`:520`, `:552`) x up to 4 fallback models (`.env.example:102`) + summary/flashcards 300s x fallbacks (`:113`, `:173`) | The timeout then kills the attempt. Attempt 2 sees status `Transcribing` and skips ("processing already started"), so the lecture stays stuck until `isStalled` (1800s heartbeat, `Lecture.php:88`) and a manual retry. Diff D2 makes this fail cleanly |
| 10 | Other jobs | VERIFIED-LOCAL (OK) | `SyncGoogleCalendarJob.php:20-24` (2 tries, 60s backoff, 300s timeout). `SyncSessionToCalendarJob.php:21-25` (3/30/120). `SendNotificationEmailJob.php:22-26` (3/30/60). All < 90, so they are safe on every connection | None |
| 11 | Worker config in repo | VERIFIED-LOCAL: no production worker definition exists | No Procfile, supervisor, Docker, nixpacks, render/fly, Forge or `.github/` files (glob + `git ls-files`). Only: `backend/composer.json:54` `queue:listen --tries=1 --timeout=0` (dev). `backend/README.md:59,135`, `backend/SPEC.md:199`, `docs/backend-phase-1.md:14` give plain `php artisan queue:work`. `.lovable/plan/...2026-08-04.md:73,96` mention Supervisor/systemd but give no command | Document the prod worker command (diff D5) |
| 12 | Production Forge worker | UNVERIFIED-PRODUCTION | Not in repo | Operator check P1 |
| 13 | Worker `--timeout` vs job `$timeout` | VERIFIED-LOCAL (clarification) | `vendor/laravel/framework/src/Illuminate/Queue/Worker.php:351-354` `timeoutForJob`: the job's `$timeout` takes precedence over the worker's `--timeout` | AUD-P1-005 premise needs correcting: a worker started with `--timeout=30/60` does **not** kill this job at 30/60s. The 1800s job timeout applies. What actually matters is `retry_after` > 1800 (and the Supervisor `stopwaitsecs` / deploy restart behaviour). Still use `--timeout=1800` for clarity |
| 14 | Scheduler | VERIFIED-LOCAL | `backend/routes/console.php:14` `calendar:sync` every 15 min. `:18` `lectures:prune-uploads` hourly | Prod needs a `schedule:run` cron (operator check P3) |
| 15 | Reverb `allowed_origins = ['*']` (AUD-P2-004) | RISK (low) | `backend/config/reverb.php:52` | Make it env-driven (diff D3). Impact is limited: every broadcast is on private channels (`app/Events/AppNotificationCreated.php:23`, `ConversationMessageSent.php:23`, `routes/channels.php:6,15`), which need bearer auth at `routes/api.php:98` |
| 16 | Reverb client options fallback `https:443` | RISK (low) | `config/reverb.php:47-50`, `config/broadcasting.php:15-18`: `REVERB_PORT` default 443, `REVERB_SCHEME` default `https`, `REVERB_HOST` default null | If prod omits `REVERB_HOST`, server-side broadcast publish fails. That failure is caught (`MessageController.php:175`, `NotificationService.php:46`), so realtime breaks silently. Verify prod env |
| 17 | Reverb server bind | VERIFIED-LOCAL | `config/reverb.php:10-11` `0.0.0.0:8080` defaults | Fine behind a proxy. Make sure port 8080 isn't publicly exposed without TLS |
| 18 | Reverb app credentials defaults | VERIFIED-LOCAL (OK) | `config/reverb.php:43-45`, `broadcasting.php:11-13`: no hardcoded defaults (null). `.env.example:119-121` empty | None |
| 19 | Reverb port mismatch in examples | RISK (dev only) | `backend/.env.example:123` `REVERB_PORT=8080`, with no `REVERB_SERVER_PORT`. Root `.env.example:10` `VITE_REVERB_PORT=8081` ("Vite already occupies 8080"). `FRONTEND_URL=http://localhost:8080` (`backend/.env.example:136`). Local `.env` uses 8081/8081 | Align backend example (diff D4) |
| 20 | Frontend Echo fallbacks | VERIFIED-LOCAL (OK) | `src/lib/realtime.ts:55` no key means no connection. `:63` scheme falls back to `https` in prod builds. `:69-70` host falls back to the API host (`apiOriginHost`), not a hardcoded production host. `:72-73` ports 443/8081 | None. Prod build must set `VITE_REVERB_*` |
| 21 | Frontend API fallback (AUD-P2-027) | VERIFIED-LOCAL: FIXED at HEAD | `src/lib/api.ts:34-47` (file lines): configured value, then DEV `http://127.0.0.1:8000/api/v1`, then same-origin `/api/v1` with a console warning. There is no `api.talimi.co` fallback (comment at `:28` records the fix) | Close AUD-P2-027. Optionally fail the build when the variable is unset |
| 22 | `APP_DEBUG`/`APP_ENV` (AUD-P2-031) | VERIFIED-LOCAL (code defaults safe), UNVERIFIED-PRODUCTION | `config/app.php:29` env default `production`, `:42` debug default `false`. `backend/.env.example:2,4` `local`/`true` (normal for dev). Local `.env` `local`/`true` | Check prod `APP_DEBUG=false` (P4) |
| 23 | `LOG_LEVEL` | RISK (low) | `backend/.env.example:21` `debug`. `config/logging.php:64,71` default `debug` | Prod should be `warning`/`error` (P4) |
| 24 | Vite proxy / timeouts | VERIFIED-LOCAL (N/A) | `vite.config.ts:25-34` has no `server.proxy`. The frontend calls the API cross-origin directly (`api.ts`) | None |
| 25 | Synchronous AI endpoints vs gateway timeouts | RISK (medium, UNVERIFIED prod limits) | `AskAiController.php:53`, `AssistantController.php:90`, `GlossaryController.php:106`, `QuizController.php:66` call AI inline. Gemini `timeout: 300` per model (`GeminiService.php:258,322,364`) x fallback models (`generateContentWithFallback` `:596`). OpenAI 300s (`OpenAiService.php:375`) | Typical nginx `fastcgi_read_timeout`/Cloudflare is 60-100s, so slow AI replies produce 502/504 while the backend keeps spending tokens. Lower the per-call timeout for interactive endpoints, or align prod nginx/FPM (P5) |
| 26 | Capacitor server URL | VERIFIED-LOCAL (note) | `mobile/capacitor.config.ts:10` `https://beta.talimi.co/login?talimi_app=1`. `:12` allowNavigation beta/api. `:8` `loggingBehavior: "debug"` | The app is a remote-URL wrapper pinned to **beta**. Confirm it is intended for store builds. Set logging to `production`/`none` for release |
| 27 | CORS | RISK (low-medium) | `config/cors.php:20-24` patterns `#^https://.*\.lovable\.app$#` and `.*\.lovableproject\.com`, with `supports_credentials => true` (`:41`). Any third-party Lovable app origin gets credentialed CORS. `127.0.0.1:8080` is not allowed (only `localhost:8080`, `:15`) | Narrow to the project's own Lovable subdomains (diff D6). Auth is a bearer token in localStorage (`api.ts`), and the default `SANCTUM_STATEFUL_DOMAINS` excludes lovable, so cookie-session abuse needs prod stateful domains to include them (P6) |
| 28 | Sanctum stateful / session | VERIFIED-LOCAL | `bootstrap/app.php:20` `statefulApi()`. `config/sanctum.php:21-25` defaults to localhost entries plus APP_URL. `config/session.php:159` domain default null, `:172` secure null, `:202` same_site lax. `.env.example:34` `SESSION_DOMAIN=null` | Prod: set `SESSION_SECURE_COOKIE=true`. Confirm `SANCTUM_STATEFUL_DOMAINS` (P6) |
| 29 | Filesystem | VERIFIED-LOCAL | `config/filesystems.php:11` default `local`. Lectures on `private` disk `storage/app/private` (`:28-33`) | Prod disk must be persistent and shared between web and worker (same host, or S3) (P7) |
| 30 | Hardcoded email API key default | RISK (high, secret in VCS) | `backend/config/services.php:95` `env('TALIMI_EMAIL_API_KEY', '<32-hex literal, redacted>')`. `backend/.env.example:75` also has a non-empty value | Remove the default (diff D7) and rotate the key with the provider |
| 31 | CI workflows | VERIFIED-LOCAL: none | No `.github/` directory | Optional: add CI |
| 32 | `config:show queue` / `about` in worktree | VERIFIED-LOCAL | They ran successfully, but the worktree has **no `.env`** (only `.env.example`), so the output shows code defaults | See section 3.5 |

**Key answer:** `retry_after` is below 1800 for `redis` (90, `queue.php:71`) and `beanstalkd` (90, `queue.php:51`). SQS has no `retry_after`: it relies on the queue's VisibilityTimeout. The configured and documented connection is `database`, with `retry_after = 2000` (> 1800, a 200s margin). The current local config therefore satisfies the rule. Production is unverified.

## 2. Detailed findings

### 2.1 Lecture job and queue (AUD-P1-005)
- `ProcessLectureJob` (`backend/app/Jobs/ProcessLectureJob.php`): `tries=3` (:30), `backoff=60` (:32), `PROVIDER_OUTAGE_RETRY_DELAY_SECONDS=300` (:34), `timeout=1800` (:40). There is no `failOnTimeout` (default false), no `retryUntil`, and no `maxExceptions`.
- Idempotency guard: `claimLectureForProcessing()` updates status atomically, but only from `Uploaded|Queued` to `Transcribing`. A duplicate delivery while the job is running (for example, `retry_after` expiring on Redis) finds `Transcribing` and returns without work. **The duplicate-paid-call risk is therefore mitigated by the guard even if `retry_after` is short.** What remains: the duplicate's successful return deletes the job record while the first worker is still running. It also burns attempts.
- Timeout path: the SIGALRM handler (`Worker.php:302-330`) marks the job failed only if attempts are exhausted or `failOnTimeout` is set. Otherwise the job stays reserved until `retry_after` (2000s) and runs again. Attempt 2 sees `Transcribing` (not `Failed`) and skips (`claimLectureForProcessing` final branch). The lecture stays in `Transcribing` until `LectureRetry::isStalled` (heartbeat 1800s, `Lecture.php:88,118`) lets a user or admin retry. With `failOnTimeout = true`, `failed()` would run. It receives a `TimeoutExceededException`, which extends `MaxAttemptsExceededException` (`vendor/.../Queue/TimeoutExceededException.php:5`). `shouldRescheduleProviderRetry` then reschedules provider-outage lectures or marks the lecture `Failed` with a notification. That is clean.
- Worker timeout precedence: `Worker::timeoutForJob` returns the job's `$timeout` when it is set. The earlier audit's "worker used 30s" therefore did not cut this job short (on Windows there is no pcntl, so no timeout is enforced at all). On Linux prod with pcntl, the effective kill is at 1800s regardless of `--timeout`. Job `$tries=3` likewise overrides the worker's `--tries`.
- Restarts: `queue:restart` and Forge deploy restarts wait for the current job to finish. Supervisor's `stopwaitsecs` (Forge default ~ 1 hour on newer versions; older configs use 10s) must be >= 1800, or a deploy SIGKILLs mid-transcription. UNVERIFIED.
- `dispatchAfterResponse` rescue (`LectureController.php:134,160`): the whole pipeline runs synchronously in the HTTP worker after the response is sent. It has no queue timeout and no retries, and it ties up an FPM child for up to about 30 minutes. It is guarded by the same atomic claim.

### 2.2 Worker definitions found
| Location | Command | --timeout | --tries | --queue |
|---|---|---|---|---|
| `backend/composer.json:54` (composer `dev`) | `php artisan queue:listen --tries=1 --timeout=0` | 0 (job's 1800 overrides) | 1 (job's 3 overrides) | default |
| `backend/README.md:59`, `:135` | `php artisan queue:work` | default 60 (job overrides) | default 1 (job overrides) | default |
| `backend/SPEC.md:199` | `php artisan queue:work` | same | same | default |
| `docs/backend-phase-1.md:14` | `php artisan queue:work` | same | same | default |
| `.lovable/plan/phase-1-api-completion...md:73`, `talimi-phase-1-frontend...md:96` | prose: "process manager", "Supervisor/systemd" | n/a | n/a | n/a |
| Production Forge daemon | **UNVERIFIED (not in repo)** | ? | ? | ? |

`backend/README.md:136-142` documents the `retry_after > 1800` rule and `DB_QUEUE_RETRY_AFTER=2000`. That is good. It does not give a production worker command.

### 2.3 Reverb / broadcasting (AUD-P2-004)
- `config/reverb.php:52` `allowed_origins => ['*']` is hardcoded and not env-driven. Reverb checks the browser `Origin` header (`vendor/laravel/reverb/src/Protocols/Pusher/Server.php:190`). The only broadcasts are `PrivateChannel`s, authorized via `POST /api/v1/broadcasting/auth` (`routes/api.php:98`) with a bearer token. A foreign origin can connect and subscribe to nothing private, so the risk is connection exhaustion or DoS rather than data exposure. Classification: LOW.
- Client options default to `https`/`443` with `host=null` (`reverb.php:47-50`, `broadcasting.php:15-18`). If prod leaves out `REVERB_HOST`, publishing fails. The failure is swallowed by try/catch (`MessageController.php:175`, `NotificationService.php:46`), so realtime breaks without an error. Classification: LOW (silent failure). There is no fallback to a production host.
- `BROADCAST_CONNECTION` code default is `null` (`broadcasting.php:5`). `.env.example:36` sets `reverb`. A prod env that leaves it out disables realtime silently.
- Frontend (`src/lib/realtime.ts`): no key means no Echo (:54-55). The scheme fallback is `https` in prod (:63). The host fallback is the API host (:26-35, :69-70). There is no hardcoded production host, so the fallbacks are safe. Events are `ShouldBroadcastNow` (sync, in request), which needs no queue worker.
- Example mismatch: backend `.env.example:123` `REVERB_PORT=8080` collides with Vite/`FRONTEND_URL` 8080, while root `.env.example:10` and local `.env` use 8081. Dev-only.

### 2.4 Deployment configuration
- APP: code defaults are safe (`app.php:29` production, `:42` debug false). The example file is dev-oriented (`local`/`true`). AUD-P2-031 is a production-only concern (UNVERIFIED).
- Frontend API (AUD-P2-027): fixed. `src/lib/api.ts` `resolveApiBaseUrl()` has no production fallback.
- Vite: no proxy (`vite.config.ts`), so there are no Vite timeouts in the path.
- Synchronous AI: four controllers call AI inline with 300s-per-model timeouts plus fallbacks. Production gateway limits are unknown.
- Capacitor: remote URL to `beta.talimi.co` (`capacitor.config.ts:10`), with `loggingBehavior: "debug"` (:8).
- CORS: credentialed, and wildcard over all `*.lovable.app` / `*.lovableproject.com` (`cors.php:21-22`) and `*.talimi.co` (:23).
- Session/Sanctum: `statefulApi()` is on. Cookie `secure` is env-dependent (null by default).
- Filesystem: local/private disk. The worker and web must share storage.
- Logging: `debug` by default.
- Secret in VCS: `config/services.php:95` has a hardcoded TALIMI_EMAIL API key default (value redacted here).
- CI: none.

### 2.5 Artisan output (worktree, no `.env`, so code defaults)
`php artisan config:show queue` (non-secret excerpt):
```
default .. database
connections > database > queue .. default
connections > database > retry_after .. 2000
connections > database > after_commit .. true
connections > beanstalkd > retry_after .. 90
connections > sqs > (no retry_after)
connections > redis > retry_after .. 90
failed > driver .. database-uuids
```
`php artisan about`:
```
Laravel 13.26.1, PHP 8.3.33, Environment production, Debug OFF, URL localhost
Config/Events/Routes/Views NOT CACHED
Broadcasting null, Cache database, Database sqlite, Logs stack/single,
Mail log, Queue database, Session database; public/storage NOT LINKED
```
(Environment `production` / Broadcasting `null` come from the code defaults because the worktree lacks `.env`. Contrary to the brief, `.env` was not present in `C:\Eazisols\talimi-wt\f\backend`.)
Local main-checkout `.env` (allowlisted, non-secret values): `APP_ENV=local`, `APP_DEBUG=true`, `LOG_LEVEL=debug`, `QUEUE_CONNECTION=database`, `DB_QUEUE_RETRY_AFTER=2000`, `BROADCAST_CONNECTION=reverb`, `REVERB_HOST=localhost`, `REVERB_PORT=8081`, `REVERB_SERVER_PORT=8081`, `REVERB_SCHEME=http`, `FILESYSTEM_DISK=local`, `SUMMARY_MODEL=gemini`.

## 3. Proposed diffs (NOT applied)

D1: safe `retry_after` defaults for non-database drivers (`backend/config/queue.php`)
```diff
-            'retry_after' => (int) env('BEANSTALKD_QUEUE_RETRY_AFTER', 90),
+            'retry_after' => (int) env('BEANSTALKD_QUEUE_RETRY_AFTER', 2000),
@@
-            'retry_after' => (int) env('REDIS_QUEUE_RETRY_AFTER', 90),
+            'retry_after' => (int) env('REDIS_QUEUE_RETRY_AFTER', 2000),
```

D2: fail cleanly on timeout instead of leaving the lecture stuck in `Transcribing` (`backend/app/Jobs/ProcessLectureJob.php`). This changes behaviour. Pair it with a test asserting that `failed()` runs on `TimeoutExceededException`.
```diff
     public int $timeout = 1800;
+
+    /** A timed-out attempt cannot resume; the claim guard would make the retry a no-op. */
+    public bool $failOnTimeout = true;
```

D3: env-driven Reverb origins (`backend/config/reverb.php:52`)
```diff
-                'allowed_origins' => ['*'],
+                'allowed_origins' => array_filter(explode(',', (string) env('REVERB_ALLOWED_ORIGINS', '*'))),
```
Then in prod: `REVERB_ALLOWED_ORIGINS=beta.talimi.co,talimi.co,www.talimi.co` (Reverb matches on hostname).

D4: align backend example ports (`backend/.env.example`)
```diff
-REVERB_PORT=8080
+REVERB_PORT=8081
+REVERB_SERVER_PORT=8081
```

D5: document the production worker (`backend/README.md`, after the `DB_QUEUE_RETRY_AFTER` block)
```diff
+Production worker (Forge daemon / Supervisor):
+
+    php artisan queue:work database --queue=default --timeout=1800 --tries=3 --sleep=3 --max-time=3600
+
+Supervisor `stopwaitsecs` must be >= 1800 so deploys don't SIGKILL a running transcription.
```

D6: narrow CORS patterns (`backend/config/cors.php:20-24`). The exact Lovable subdomains need owner confirmation.
```diff
-        '#^https://.*\.lovable\.app$#',
-        '#^https://.*\.lovableproject\.com$#',
+        '#^https://[a-z0-9-]+--talilmi-[a-z0-9-]+\.lovable\.app$#',
         '#^https://.*\.talimi\.co$#',
```

D7: remove the hardcoded secret default (`backend/config/services.php:95`), and blank the value in `backend/.env.example:75`
```diff
-        'api_key' => env('TALIMI_EMAIL_API_KEY', '<redacted literal>'),
+        'api_key' => env('TALIMI_EMAIL_API_KEY'),
```
Rotate the key with the provider. It has been in git history since `40d7cba`.

D8 (optional): release logging for the mobile app (`mobile/capacitor.config.ts:8`)
```diff
-  loggingBehavior: "debug",
+  loggingBehavior: process.env.NODE_ENV === "production" ? "none" : "debug",
```

## 4. Production-only checks (UNVERIFIED)

| ID | Check | Command / where |
|---|---|---|
| P1 | Forge worker command (connection, `--queue`, `--timeout`, `--tries`) and Supervisor `stopwaitsecs` | Forge > Server > Daemons/Queue. On host: `sudo cat /etc/supervisor/conf.d/*.conf`; `ps aux \| grep "queue:work"` |
| P2 | Effective queue config | `cd /home/forge/<site> && php artisan config:show queue` (confirm `default=database`, `retry_after>=2000`). Also `grep -E '^(QUEUE_CONNECTION\|DB_QUEUE_RETRY_AFTER\|REDIS_QUEUE_RETRY_AFTER)=' .env` |
| P3 | Scheduler cron | `crontab -l -u forge \| grep schedule:run` |
| P4 | Debug/env/log | `php artisan about --only=environment`; `grep -E '^(APP_ENV\|APP_DEBUG\|LOG_LEVEL)=' .env`; `curl -s https://api.talimi.co/api/v1/does-not-exist -H 'Accept: application/json'` (the response must not contain `exception`/`file`/`trace`) |
| P5 | Gateway/FPM timeouts vs sync AI and `dispatchAfterResponse` | `grep -R "fastcgi_read_timeout\|proxy_read_timeout" /etc/nginx/`; `grep -R "request_terminate_timeout\|max_execution_time" /etc/php/*/fpm/` |
| P6 | Sanctum/session/CORS | `grep -E '^(SANCTUM_STATEFUL_DOMAINS\|SESSION_DOMAIN\|SESSION_SECURE_COOKIE)=' .env`; `curl -sI -X OPTIONS https://api.talimi.co/api/v1/auth/me -H 'Origin: https://evil.lovable.app' -H 'Access-Control-Request-Method: GET'` (check whether `Access-Control-Allow-Origin` echoes it back) |
| P7 | Storage shared by web and worker | `php artisan config:show filesystems.disks.private`; confirm the worker runs on the same host/path |
| P8 | Reverb | `grep -E '^(BROADCAST_CONNECTION\|REVERB_HOST\|REVERB_PORT\|REVERB_SCHEME\|REVERB_SERVER_PORT)=' .env` (do not print keys); Forge daemon `php artisan reverb:start`; `curl -sI https://api.talimi.co/app/<key>` through the proxy (expect a 101/400 from Reverb, not nginx 404); confirm port 8080 is not publicly reachable |
| P9 | Frontend build env | Lovable/host build settings: `VITE_API_BASE_URL`, `VITE_REVERB_*` set; open the built bundle in devtools and check there is no `[Talimi] VITE_API_BASE_URL is not set` warning |
| P10 | Stuck lectures and failed jobs | `php artisan queue:failed`; `php artisan tinker --execute="echo App\Models\Lecture::whereIn('status',['transcribing','summarizing'])->where('heartbeat_at','<',now()->subMinutes(30))->count();"` |
| P11 | Email key rotation | Provider dashboard (after D7) |
