# Staging environment checklist (generated from a scan)

Generated 2026-11-10 by scanning every `env('KEY', ...)` call in `backend/config`, `backend/app`, `backend/bootstrap`, `backend/routes` and `backend/database` of the batch-5 F worktree (219 keys), plus `import.meta.env` / `process.env` in `src/` and `vite.config.ts`. Other batch-5 agents may add keys afterwards: re-run `grep -rnoE "env\('[A-Z0-9_]+'" backend/config backend/app` before deploying. Nothing here was applied to any server.

SECRET = never commit, never paste in tickets; supply through the host secret store.

## A. Keys that need a deliberate staging value

| Key | Required for staging? | Code default | Secret? | Who provides | Safe staging value / guidance |
|---|---|---|---|---|---|
| `APP_ENV` | YES | `'production' / (none)` | no | Ops | `production` (staging is a production-like build, never `local`). |
| `APP_DEBUG` | YES | `false` | no | Ops | `false`. `true` leaks exception class and file in JSON errors (AUD-P2-031). |
| `APP_KEY` | YES | `(none)` | SECRET | Ops | Generate with `php artisan key:generate --show`; unique per environment. |
| `APP_URL` | YES | `'http://localhost'` | no | Ops | Public API origin, e.g. `https://api-staging.talimi.co`. |
| `FRONTEND_URL` | YES | `'http://localhost:8080'` | no | Ops | Staging SPA origin. Password-reset links and OAuth redirects use it. |
| `DB_CONNECTION` | YES | `'sqlite'` | no | Ops | `mysql` (MySQL 8). UNVERIFIED: no MySQL was available in batch 5. |
| `DB_HOST` | YES | `'127.0.0.1' / 'localhost'` | no | Ops | Staging DB host. |
| `DB_PORT` | YES | `'1433' / '3306' / '5432'` | no | Ops | `3306`. |
| `DB_DATABASE` | YES | `'laravel' / database_path('database.sqlite'` | no | Ops | Dedicated staging schema. |
| `DB_USERNAME` | YES | `'root'` | no | Ops | Least-privilege user. |
| `DB_PASSWORD` | YES | `''` | SECRET | Ops | Unique to staging. |
| `SESSION_SECURE_COOKIE` | recommended | `(none)` | no | Ops | `true` (HTTPS). Unset by default. |
| `SESSION_DOMAIN` | no | `(none)` | no | Ops | Leave unset (SPA uses bearer tokens). |
| `SESSION_COOKIE` | no | `Str::slug(APP_NAME).'-session'` | no | Ops | Leave default (the SPA uses bearer tokens, not session cookies). |
| `SUMMARY_MAX_CONTENT_CHARS` | no | `200000` | no | Product | Hard cap on a saved summary body (422 above it). Keep the default unless legitimate summaries are larger. |
| `MESSAGING_POLL_TIMEOUT` | no | `20` | no | Dev | Seconds the message long-poll holds open. Keep `20` on staging/production (php-fpm/Reverb). Set `1` only on a local single-threaded `php artisan serve` (Windows), where a long poll blocks all other requests. |
| `SANCTUM_STATEFUL_DOMAINS` | no | `sprintf(` | no | Ops | Only if cookie auth is adopted. |
| `LOG_LEVEL` | recommended | `'critical' / 'debug'` | no | Ops | `warning` (code default is `debug`). |
| `LOG_STACK` | no | `'single'` | no | Ops | `daily` for rotation on a server. |
| `QUEUE_CONNECTION` | YES | `'database'` | no | Ops | `database`. Requires the worker daemon. |
| `DB_QUEUE_RETRY_AFTER` | no | `2000` | no | Ops | Keep 2000 (must exceed the 1800s job timeout). |
| `BROADCAST_CONNECTION` | YES if realtime | `'null'` | no | Ops | `reverb`. Default `null` disables broadcasting. |
| `REVERB_APP_ID` | YES if realtime | `(none)` | SECRET-ish | Ops | Random id. |
| `REVERB_APP_KEY` | YES if realtime | `(none)` | public (sent to browser) | Ops | Random; same as `VITE_REVERB_APP_KEY`. |
| `REVERB_APP_SECRET` | YES if realtime | `(none)` | SECRET | Ops | Random, server only. |
| `REVERB_HOST` | YES if realtime | `(none)` | no | Ops | Public hostname clients connect to. |
| `REVERB_PORT` | YES if realtime | `443` | no | Ops | `443` behind a TLS proxy. |
| `REVERB_SCHEME` | YES if realtime | `'https'` | no | Ops | `https`. |
| `REVERB_SERVER_PORT` | YES if realtime | `8080` | no | Ops | Internal bind port the proxy targets (e.g. 8081). |
| `REVERB_ALLOWED_ORIGINS` | YES if realtime | `'*'` | no | Ops | Hostnames only, e.g. `staging.talimi.co`. Code default is `*` (open). Documented by B5InfraProductionDefaultsTest. |
| `CORS_ALLOWED_ORIGINS` | YES | `(none)` | no | Ops | Exact staging SPA origin(s). Blank = production host defaults (talimi.co hosts, `*.talimi.co`, lovable previews). `*` is ignored. |
| `CORS_ALLOWED_ORIGIN_PATTERNS` | no | `(none)` | no | Ops | Regexes with `~` delimiters, only if needed. |
| `MAIL_MAILER` | YES for password reset | `'log'` | no | Ops | Password reset uses Laravel Mail (AuthController uses Password::sendResetLink), NOT the CRM. `log` = reset links only written to the log. Real delivery needs SMTP/provider credentials (external blocker). |
| `MAIL_HOST` | if smtp | `'127.0.0.1'` | no | Ops | SMTP host. |
| `MAIL_PORT` | if smtp | `2525` | no | Ops | SMTP port. |
| `MAIL_USERNAME` | if smtp | `(none)` | SECRET | Mail provider | SMTP user. |
| `MAIL_PASSWORD` | if smtp | `(none)` | SECRET | Mail provider | SMTP password. |
| `MAIL_FROM_ADDRESS` | YES for mail | `'hello@example.com'` | no | Owner | Verified sender on the sending domain. |
| `TALIMI_EMAIL_API_KEY` | YES for CRM email | `''` | SECRET | Owner / CRM provider | Rotated WebXceed key (any earlier committed value must be treated as burnt). Blank = emails skipped, requests still succeed. |
| `TALIMI_EMAIL_ENABLED` | no | `true` | no | Ops | `true`. `false` suppresses all CRM mail. |
| `TALIMI_EMAIL_ENDPOINT` | no | `'https://crm.webxceed.com/api/send-email'` | no | Ops | Default CRM endpoint. |
| `TALIMI_EMAIL_QUEUE` | no | `false` | no | Ops | Default false (inline; failures are logged, never thrown). true needs the worker. |
| `GEMINI_API_KEY` | YES for AI | `(none)` | SECRET | Owner (Google AI Studio) | Staging key with a spend cap. |
| `OPENAI_API_KEY` | only if SUMMARY_MODEL=openai | `(none)` | SECRET | Owner | Spend-capped key. |
| `SUMMARY_MODEL` | no | `'gemini'` | no | Ops | `gemini` (default). |
| `GOOGLE_CLIENT_ID` | YES for Google | `(none)` | SECRET-ish | Owner (Google Cloud) | Staging OAuth Web client. |
| `GOOGLE_CLIENT_SECRET` | YES for Google | `(none)` | SECRET | Owner | Staging OAuth client secret. |
| `GOOGLE_REDIRECT_URI` | YES for Google | `(none)` | no | Ops | `https://<api>/api/v1/auth/google/callback`, must match the console exactly. |
| `PAYMENTS_FAKE` | no | `false` | no | Ops | Leave unset/false. Ignored when APP_ENV=production. |
| `PAYMENTS_WEBHOOK_SECRET` | no | `(none)` | SECRET | Ops | Leave UNSET: the webhook answers 404. Payments are out of scope. |
| `ADMIN_SEED_EMAIL` | first admin | `'admin@talimi.co'` | no | Owner | Real admin address. |
| `ADMIN_SEED_PASSWORD` | first admin | `'Admin@12345'` | SECRET | Owner | Strong unique password. Required in production or the seeder skips. Remove from .env afterwards. |
| `ADMIN_SEED_NAME` | no | `'Talimi Admin'` | no | Owner | Display name. |
| `FILESYSTEM_DISK` | no | `'local'` | no | Ops | `local`. User files use the explicit `private` disk (storage/app/private); nothing is public. |
| `AWS_ACCESS_KEY_ID` | only if S3 | `(none)` | SECRET | Owner | No code path uses S3 today. |
| `AWS_SECRET_ACCESS_KEY` | only if S3 | `(none)` | SECRET | Owner | as above |
| `LECTURE_MAX_UPLOAD_SIZE` | no | `150 * 1024 * 1024` | no | Ops | Default 150 MB; nginx/PHP limits must allow the chunk size. |
| `LECTURE_UPLOAD_CHUNK_SIZE` | no | `5 * 1024 * 1024` | no | Ops | 5 MB, auto-capped by PHP limits. |
| `LECTURE_RESCUE_QUEUED_AFTER` | decision | `45` | no | Owner | 45s default moves queued lectures into PHP-FPM; with a healthy worker consider 900 or 0 (product decision). |
| `API_LIST_MAX_ITEMS` | no | `2000` | no | Ops | New in batch 5: cap (2000) on student list endpoints. |
| `AI_ASK_REQUIRES_SUMMARY` | decision | `false` | no | Owner | Default OFF; client decision. |
| `AI_DAILY_INTERACTIVE_CALLS` | decision | `0` | no | Owner | 0 = unlimited; client decision. |
| `LECTURE_MONTHLY_MINUTES_ENABLED` | decision | `false` | no | Owner | Default OFF; client decision. |
| `LECTURE_REJECT_UNKNOWN_DURATION` | decision | `false` | no | Owner | Default OFF. |
| `MESSAGING_RESTRICT_NEW_CONVERSATIONS` | decision | `false` | no | Owner | Default OFF. |

## B. Everything else found by the scan

Defaults are acceptable; override only when the matching feature is adopted.

| Key | Code default | Defined in | Group |
|---|---|---|---|
| `ABLY_KEY` | `(none)` | config/broadcasting.php | Ably (unused) |
| `APP_CALENDAR_TIMEZONE` | `'Asia/Jerusalem'` | config/app.php | App |
| `APP_FAKER_LOCALE` | `'en_US'` | config/app.php | App |
| `APP_FALLBACK_LOCALE` | `'en'` | config/app.php | App |
| `APP_LOCALE` | `'en'` | config/app.php | App |
| `APP_MAINTENANCE_DRIVER` | `'file'` | config/app.php | App |
| `APP_MAINTENANCE_STORE` | `'database'` | config/app.php | App |
| `APP_NAME` | `'Laravel' / 'laravel'` | config/app.php, config/cache.php, config/database.php, confi | App |
| `APP_PREVIOUS_KEYS` | `''` | config/app.php | App |
| `AUTH_GUARD` | `'web'` | config/auth.php | Auth framework |
| `AUTH_MODEL` | `User::class` | config/auth.php | Auth framework |
| `AUTH_PASSWORD_BROKER` | `'users'` | config/auth.php | Auth framework |
| `AUTH_PASSWORD_RESET_TOKEN_TABLE` | `'password_reset_tokens'` | config/auth.php | Auth framework |
| `AUTH_PASSWORD_TIMEOUT` | `10800` | config/auth.php | Auth framework |
| `AWS_BUCKET` | `(none)` | config/filesystems.php | Config tuning |
| `AWS_DEFAULT_REGION` | `'us-east-1' / (none)` | config/cache.php, config/filesystems.php, config/queue.php,  | Config tuning |
| `AWS_ENDPOINT` | `(none)` | config/filesystems.php | Config tuning |
| `AWS_URL` | `(none)` | config/filesystems.php | Config tuning |
| `AWS_USE_PATH_STYLE_ENDPOINT` | `false` | config/filesystems.php | Config tuning |
| `BEANSTALKD_QUEUE` | `'default'` | config/queue.php | Beanstalkd (unused) |
| `BEANSTALKD_QUEUE_HOST` | `'localhost'` | config/queue.php | Beanstalkd (unused) |
| `BEANSTALKD_QUEUE_RETRY_AFTER` | `2000` | config/queue.php | Beanstalkd (unused) |
| `CACHE_PREFIX` | `Str::slug((string` | config/cache.php | Cache |
| `CACHE_STORAGE_DISK` | `(none)` | config/cache.php | Cache |
| `CACHE_STORAGE_PATH` | `'framework/cache/data'` | config/cache.php | Cache |
| `CACHE_STORE` | `'database' / env('CACHE_DRIVER', 'file'` | config/cache.php, config/purify.php | Cache |
| `DB_CACHE_CONNECTION` | `(none)` | config/cache.php | Cache |
| `DB_CACHE_LOCK_CONNECTION` | `(none)` | config/cache.php | Cache |
| `DB_CACHE_LOCK_TABLE` | `(none)` | config/cache.php | Cache |
| `DB_CACHE_TABLE` | `'cache'` | config/cache.php | Cache |
| `DB_CHARSET` | `'utf8' / 'utf8mb4'` | config/database.php | Database |
| `DB_COLLATION` | `'utf8mb4_unicode_ci'` | config/database.php | Database |
| `DB_ENCRYPT` | `'yes'` | config/database.php | Database |
| `DB_FOREIGN_KEYS` | `true` | config/database.php | Database |
| `DB_QUEUE` | `'default'` | config/queue.php | Database |
| `DB_QUEUE_CONNECTION` | `(none)` | config/queue.php | Database |
| `DB_QUEUE_TABLE` | `'jobs'` | config/queue.php | Database |
| `DB_SOCKET` | `''` | config/database.php | Database |
| `DB_SSLMODE` | `'prefer'` | config/database.php | Database |
| `DB_TRUST_SERVER_CERTIFICATE` | `'false'` | config/database.php | Database |
| `DB_URL` | `(none)` | config/database.php | Database |
| `DYNAMODB_CACHE_TABLE` | `'cache'` | config/cache.php | DynamoDB (unused) |
| `DYNAMODB_ENDPOINT` | `(none)` | config/cache.php | DynamoDB (unused) |
| `GEMINI_BASE_URL` | `'https://generativelanguage.googleapis.com'` | config/services.php | Gemini tuning |
| `GEMINI_FILE_POLL_ATTEMPTS` | `180` | config/services.php | Gemini tuning |
| `GEMINI_FILE_POLL_SECONDS` | `5` | config/services.php | Gemini tuning |
| `GEMINI_GENERATE_TIMEOUT` | `300` | config/services.php | Gemini tuning |
| `GEMINI_SUMMARY_FALLBACK_MODELS` | `'gemini-3.6-flash,gemini-3.7-flash,gemini-3.5-flas` | config/services.php | Gemini tuning |
| `GEMINI_SUMMARY_MODEL` | `'gemini-3.6-flash'` | config/services.php | Gemini tuning |
| `GEMINI_TRANSCRIBE_FALLBACK_MODELS` | `'gemini-3.5-transcribe,gemini-3.6-flash,gemini-3.7` | config/services.php | Gemini tuning |
| `GEMINI_TRANSCRIBE_MODEL` | `'gemini-3.5-transcribe'` | config/services.php | Gemini tuning |
| `GOOGLE_API_BASE` | `'https://www.googleapis.com'` | config/services.php | Google tuning |
| `GOOGLE_CALENDAR_SYNC_BUDGET` | `15` | config/services.php | Google tuning |
| `GOOGLE_OAUTH_AUTH_URL` | `'https://accounts.google.com/o/oauth2/v2/auth'` | config/services.php | Google tuning |
| `GOOGLE_OAUTH_REVOKE_URL` | `'https://oauth2.googleapis.com/revoke'` | config/services.php | Google tuning |
| `GOOGLE_OAUTH_TOKEN_URL` | `'https://oauth2.googleapis.com/token'` | config/services.php | Google tuning |
| `LECTURE_MONTHLY_MINUTES_FREE` | `120` | config/services.php | Config tuning |
| `LECTURE_UPLOAD_TTL_HOURS` | `24` | config/services.php | Config tuning |
| `LOG_CHANNEL` | `'stack'` | config/logging.php | Logging |
| `LOG_DAILY_DAYS` | `14` | config/logging.php | Logging |
| `LOG_DEPRECATIONS_CHANNEL` | `'null'` | config/logging.php | Logging |
| `LOG_DEPRECATIONS_TRACE` | `false` | config/logging.php | Logging |
| `LOG_PAPERTRAIL_HANDLER` | `SyslogUdpHandler::class` | config/logging.php | Logging |
| `LOG_SLACK_EMOJI` | `':boom:'` | config/logging.php | Logging |
| `LOG_SLACK_USERNAME` | `env('APP_NAME', 'Laravel'` | config/logging.php | Logging |
| `LOG_SLACK_WEBHOOK_URL` | `(none)` | config/logging.php | Logging |
| `LOG_STDERR_FORMATTER` | `(none)` | config/logging.php | Logging |
| `LOG_SYSLOG_FACILITY` | `LOG_USER` | config/logging.php | Logging |
| `MAIL_EHLO_DOMAIN` | `parse_url((string` | config/mail.php | Mail |
| `MAIL_FROM_NAME` | `env('APP_NAME', 'Laravel'` | config/mail.php | Mail |
| `MAIL_LOG_CHANNEL` | `(none)` | config/mail.php | Mail |
| `MAIL_SCHEME` | `(none)` | config/mail.php | Mail |
| `MAIL_SENDMAIL_PATH` | `'/usr/sbin/sendmail -bs -i'` | config/mail.php | Mail |
| `MAIL_URL` | `(none)` | config/mail.php | Mail |
| `MEMCACHED_HOST` | `'127.0.0.1'` | config/cache.php | Memcached (unused) |
| `MEMCACHED_PASSWORD` | `(none)` | config/cache.php | Memcached (unused) |
| `MEMCACHED_PERSISTENT_ID` | `(none)` | config/cache.php | Memcached (unused) |
| `MEMCACHED_PORT` | `11211` | config/cache.php | Memcached (unused) |
| `MEMCACHED_USERNAME` | `(none)` | config/cache.php | Memcached (unused) |
| `MYSQL_ATTR_SSL_CA` | `(none)` | config/database.php | Database |
| `OPENAI_BASE_URL` | `'https://api.openai.com/v1'` | config/services.php | OpenAI tuning |
| `OPENAI_CHAT_TIMEOUT` | `300` | config/services.php | OpenAI tuning |
| `OPENAI_SUMMARY_MODEL` | `'gpt-4o-mini'` | config/services.php | OpenAI tuning |
| `OPENAI_TRANSCRIBE_MAX_FILE_SIZE` | `25 * 1024 * 1024` | config/services.php | OpenAI tuning |
| `OPENAI_TRANSCRIBE_MODEL` | `'gpt-transcribe'` | config/services.php | OpenAI tuning |
| `OPENAI_TRANSCRIBE_TIMEOUT` | `900` | config/services.php | OpenAI tuning |
| `PAPERTRAIL_PORT` | `(none)` | config/logging.php | Unused |
| `PAPERTRAIL_URL` | `(none)` | config/logging.php | Unused |
| `POSTMARK_API_KEY` | `(none)` | config/services.php | Unused mailer |
| `POSTMARK_MESSAGE_STREAM_ID` | `(none)` | config/mail.php | Unused mailer |
| `PUSHER_APP_CLUSTER` | `'mt1' / (none)` | config/broadcasting.php | Pusher (unused; Reverb is the broadcaster) |
| `PUSHER_APP_ID` | `(none)` | config/broadcasting.php | Pusher (unused; Reverb is the broadcaster) |
| `PUSHER_APP_KEY` | `(none)` | config/broadcasting.php | Pusher (unused; Reverb is the broadcaster) |
| `PUSHER_APP_SECRET` | `(none)` | config/broadcasting.php | Pusher (unused; Reverb is the broadcaster) |
| `PUSHER_HOST` | `(none)` | config/broadcasting.php | Pusher (unused; Reverb is the broadcaster) |
| `PUSHER_PORT` | `443` | config/broadcasting.php | Pusher (unused; Reverb is the broadcaster) |
| `PUSHER_SCHEME` | `'https'` | config/broadcasting.php | Pusher (unused; Reverb is the broadcaster) |
| `QUEUE_FAILED_DRIVER` | `'database-uuids'` | config/queue.php | Config tuning |
| `REDIS_BACKOFF_ALGORITHM` | `'decorrelated_jitter'` | config/database.php | Redis (unused unless Redis is adopted) |
| `REDIS_BACKOFF_BASE` | `100` | config/database.php | Redis (unused unless Redis is adopted) |
| `REDIS_BACKOFF_CAP` | `1000` | config/database.php | Redis (unused unless Redis is adopted) |
| `REDIS_CACHE_CONNECTION` | `'cache'` | config/cache.php | Redis (unused unless Redis is adopted) |
| `REDIS_CACHE_DB` | `'1'` | config/database.php | Redis (unused unless Redis is adopted) |
| `REDIS_CACHE_LOCK_CONNECTION` | `'default'` | config/cache.php | Redis (unused unless Redis is adopted) |
| `REDIS_CLIENT` | `'phpredis'` | config/database.php | Redis (unused unless Redis is adopted) |
| `REDIS_CLUSTER` | `'redis'` | config/database.php | Redis (unused unless Redis is adopted) |
| `REDIS_DB` | `'0'` | config/database.php, config/reverb.php | Redis (unused unless Redis is adopted) |
| `REDIS_HOST` | `'127.0.0.1'` | config/database.php, config/reverb.php | Redis (unused unless Redis is adopted) |
| `REDIS_MAX_RETRIES` | `3` | config/database.php | Redis (unused unless Redis is adopted) |
| `REDIS_PASSWORD` | `(none)` | config/database.php, config/reverb.php | Redis (unused unless Redis is adopted) |
| `REDIS_PERSISTENT` | `false` | config/database.php | Redis (unused unless Redis is adopted) |
| `REDIS_PORT` | `'6379'` | config/database.php, config/reverb.php | Redis (unused unless Redis is adopted) |
| `REDIS_PREFIX` | `Str::slug((string` | config/database.php | Redis (unused unless Redis is adopted) |
| `REDIS_QUEUE` | `'default'` | config/queue.php | Redis (unused unless Redis is adopted) |
| `REDIS_QUEUE_CONNECTION` | `'default'` | config/queue.php | Redis (unused unless Redis is adopted) |
| `REDIS_QUEUE_RETRY_AFTER` | `2000` | config/queue.php | Redis (unused unless Redis is adopted) |
| `REDIS_TIMEOUT` | `60` | config/reverb.php | Redis (unused unless Redis is adopted) |
| `REDIS_URL` | `(none)` | config/database.php, config/reverb.php | Redis (unused unless Redis is adopted) |
| `REDIS_USERNAME` | `(none)` | config/database.php, config/reverb.php | Redis (unused unless Redis is adopted) |
| `RESEND_API_KEY` | `(none)` | config/services.php | Unused mailer |
| `REVERB_APP_ACCEPT_CLIENT_EVENTS_FROM` | `'members'` | config/reverb.php | Reverb tuning |
| `REVERB_APP_ACTIVITY_TIMEOUT` | `30` | config/reverb.php | Reverb tuning |
| `REVERB_APP_MAX_CONNECTIONS` | `(none)` | config/reverb.php | Reverb tuning |
| `REVERB_APP_MAX_MESSAGE_SIZE` | `10_000` | config/reverb.php | Reverb tuning |
| `REVERB_APP_PING_INTERVAL` | `60` | config/reverb.php | Reverb tuning |
| `REVERB_APP_RATE_LIMITING_ENABLED` | `false` | config/reverb.php | Reverb tuning |
| `REVERB_APP_RATE_LIMIT_DECAY_SECONDS` | `60` | config/reverb.php | Reverb tuning |
| `REVERB_APP_RATE_LIMIT_MAX_ATTEMPTS` | `60` | config/reverb.php | Reverb tuning |
| `REVERB_APP_RATE_LIMIT_TERMINATE` | `false` | config/reverb.php | Reverb tuning |
| `REVERB_MAX_REQUEST_SIZE` | `10_000` | config/reverb.php | Reverb tuning |
| `REVERB_PULSE_INGEST_INTERVAL` | `15` | config/reverb.php | Reverb tuning |
| `REVERB_SCALING_CHANNEL` | `'reverb'` | config/reverb.php | Reverb tuning |
| `REVERB_SCALING_ENABLED` | `false` | config/reverb.php | Reverb tuning |
| `REVERB_SERVER` | `'reverb'` | config/reverb.php | Reverb tuning |
| `REVERB_SERVER_HOST` | `'0.0.0.0'` | config/reverb.php | Reverb tuning |
| `REVERB_SERVER_PATH` | `''` | config/broadcasting.php, config/reverb.php | Reverb tuning |
| `REVERB_TELESCOPE_INGEST_INTERVAL` | `15` | config/reverb.php | Reverb tuning |
| `SANCTUM_TOKEN_PREFIX` | `''` | config/sanctum.php | Config tuning |
| `SESSION_CONNECTION` | `(none)` | config/session.php | Session |
| `SESSION_DRIVER` | `'database'` | config/session.php | Session |
| `SESSION_ENCRYPT` | `false` | config/session.php | Session |
| `SESSION_EXPIRE_ON_CLOSE` | `false` | config/session.php | Session |
| `SESSION_HTTP_ONLY` | `true` | config/session.php | Session |
| `SESSION_LIFETIME` | `120` | config/session.php | Session |
| `SESSION_PARTITIONED_COOKIE` | `false` | config/session.php | Session |
| `SESSION_PATH` | `'/'` | config/session.php | Session |
| `SESSION_SAME_SITE` | `'lax'` | config/session.php | Session |
| `SESSION_STORE` | `(none)` | config/session.php | Session |
| `SESSION_TABLE` | `'sessions'` | config/session.php | Session |
| `SLACK_BOT_USER_DEFAULT_CHANNEL` | `(none)` | config/services.php | Unused |
| `SLACK_BOT_USER_OAUTH_TOKEN` | `(none)` | config/services.php | Unused |
| `SQS_PREFIX` | `'https://sqs.us-east-1.amazonaws.com/your-account-` | config/queue.php | SQS (unused) |
| `SQS_QUEUE` | `'default'` | config/queue.php | SQS (unused) |
| `SQS_SUFFIX` | `(none)` | config/queue.php | SQS (unused) |
| `TALIMI_EMAIL_FROM` | `'Talimi'` | config/services.php | Config tuning |
| `TALIMI_EMAIL_FROM_NAME` | `'Talimi'` | config/services.php | Config tuning |
| `TALIMI_EMAIL_TIMEOUT` | `15` | config/services.php | Config tuning |

## C. Frontend (Vite) keys

| Key | Required? | Guidance |
|---|---|---|
| `VITE_API_BASE_URL` | YES (build time) | `https://<api-staging>/api/v1`. If unset in a production build the SPA uses same-origin `/api/v1` with a console warning (`src/lib/api.ts`); there is no `api.talimi.co` fallback. |
| `VITE_REVERB_APP_KEY` | YES if realtime | Same value as backend `REVERB_APP_KEY` (public). |
| `VITE_REVERB_HOST`, `VITE_REVERB_PORT`, `VITE_REVERB_SCHEME` | YES if realtime | e.g. `api-staging.talimi.co`, `443`, `https`. |
| `ENABLE_LOVABLE_MCP` (process env, build tooling) | NO | Leave unset. |

VITE_* values are compiled into the public bundle: never put secrets there.

## D. Host settings that gate behaviour (not env keys)

- PHP-FPM `upload_max_filesize` / `post_max_size` >= chunk size (5 MB default, auto-capped by the app); nginx `client_max_body_size` >= the same. Book/avatar/certificate uploads have their own validation sizes: set nginx to at least the largest (books allow up to 100 MB (`StoreBookRequest`), so set nginx to at least 100m or rely on chunking only for lectures).
- nginx `fastcgi_read_timeout` / proxy timeout >= 330s for synchronous AI endpoints (300s per model).
- PHP CLI used by the worker needs `pcntl` (enforces the 1800s job timeout).
- Supervisor `stopwaitsecs` >= 1900 for the queue daemon.
- MySQL `time_zone` = `+00:00` (UTC) and charset `utf8mb4`.
