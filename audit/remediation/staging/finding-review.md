# Re-review of earlier P1/P2 findings and MySQL static review (batch 5, agent F)

Classes: FIXED (evidence) / OPEN-CODE (fixed now, or small and listed) / OPEN-DECISION (client or owner) / OPEN-EXTERNAL (needs outside access). Evidence was gathered on 2026-11-10 in the F worktree; "test" means a PHPUnit file under `backend/tests/Feature`.

## 1. P1 findings
| ID | Class | Evidence |
|---|---|---|
| AUD-P1-001 reset 500 | FIXED | `PasswordResetTest`; `AppServiceProvider::boot` `ResetPassword::createUrlUsing` (SPA URL). Real mail delivery: OPEN-EXTERNAL (reset uses Laravel Mail, `MAIL_MAILER`) |
| AUD-P1-002 committed key | FIXED in files / OPEN-EXTERNAL rotation | `config/services.php` `api_key` default `''`; `PaymentSecurityTest`; B5 `B5InfraProductionDefaultsTest::test_email_api_key_has_no_committed_default...`. Key remains in git history: rotate |
| AUD-P1-003 webhook | FIXED | `PaymentSecurityTest`; B5 test asserts secret null => disabled; smoke script probes it |
| AUD-P1-004 book course_id | FIXED | `BookCourseOwnershipTest` |
| AUD-P1-005 worker timeout | FIXED in code (retry_after, failOnTimeout) / OPEN-EXTERNAL daemon | `QueueAndRealtimeConfigTest`, `LectureFailureRecoveryTest`; Forge command in `deployment-instructions.md` |
| AUD-P1-006 PAYMENTS_FAKE | FIXED | `services.php:126`; B5 test: `PAYMENTS_FAKE=true` + production => false |

## 2. P2 findings (the ones in infra scope plus all others by status)
| ID | Class | Evidence / action |
|---|---|---|
| P2-001 PHPUnit env leakage | FIXED | phpunit.xml pins; 620 baseline green |
| P2-002/029 Purifier allowlist | OPEN-DECISION | XSS never demonstrated; allowlist vs SPEC is a product call |
| **P2-003 unbounded lists** | **FIXED (batch 5)** | `App\Support\ListCap` applied to courses, summaries, books, decks, quizzes, glossary, sessions, message history. Default cap `API_LIST_MAX_ITEMS=2000`, optional `?limit=&offset=`; frontend unchanged (no param sent). `B5InfraListCapTest` (6 tests; 3 fail when the cap is removed). Not done: a `total`/`has_more` envelope (would change the response shape) |
| P2-004 Reverb `*` | FIXED in code (env-driven) / OPEN-EXTERNAL value | default stays `*`; `B5InfraProductionDefaultsTest` documents default vs narrowed. Staging must set `REVERB_ALLOWED_ORIGINS` |
| P2-005 mobile language switcher | FIXED (batch 3) | feature-status row 53 |
| P2-006/007 groups, WhatsApp | OPEN-DECISION | WhatsApp out of phase 1; group reports now reach admins (batch 4) |
| P2-008 Capacitor beta | OPEN-DECISION | diff proposed in `deployment-instructions.md` s9; file untouched |
| P2-009 docs | PARTIAL | `DEVELOPMENT.md` correct stack; README root is a Lovable brief |
| P2-010 token in localStorage | OPEN-DECISION (report only) | `src/lib/api.ts`; mitigations: nosniff/headers added, login throttle added. Cookie auth would need CSRF + Sanctum stateful setup |
| P2-011 Drive email | FIXED (batch 4) | `users.google_email`, migration 150000 |
| P2-012 DM any user | OPEN-DECISION | `MESSAGING_RESTRICT_NEW_CONVERSATIONS` flag exists, OFF |
| P2-013 synchronous AI | OPEN-EXTERNAL (proxy timeouts) | nginx/FPM >= 330 s in the checklist |
| P2-014 ffmpeg CDN | OPEN-DECISION | self-hosting `@ffmpeg/core` needs an install; CSP not in place |
| P2-015 unknown duration | OPEN-DECISION | flag `LECTURE_REJECT_UNKNOWN_DURATION` OFF |
| P2-016 English leftovers | OPEN-CODE (other agents) | not infra |
| P2-017 tsc | FIXED | |
| P2-018 Supabase leftovers | PARTIAL | optional tooling only |
| P2-019 dup nav | not re-tested | report only |
| P2-021 MCP Windows | FIXED | |
| P2-022 live Google | OPEN-EXTERNAL | checklist S1 |
| P2-023 non-JSON 401 | FIXED | `bootstrap/app.php` `redirectGuestsTo`/`shouldRenderJsonWhen`; smoke script; `AuthAndAdminAccessTest` |
| P2-024 delete = suspend | OPEN-DECISION | |
| P2-025 admin middleware | FIXED | `EnsureUserIsAdmin`, `AuthAndAdminAccessTest` |
| P2-026 Ask AI | OPEN-DECISION | flags `AI_ASK_REQUIRES_SUMMARY`, `AI_DAILY_INTERACTIVE_CALLS` OFF |
| P2-027 FE default API | FIXED | `src/lib/api.ts` |
| P2-028 seed flag | FIXED / documented | |
| P2-030 two mail stacks | OPEN-DECISION | reset = Laravel Mail, notifications = CRM; both documented in env checklist |
| P2-031 APP_DEBUG | FIXED in code defaults; OPEN-EXTERNAL value | `app.php` default false; B5 test; smoke script checks no `exception`/`file` keys |
| P2-032 monthly minutes | OPEN-DECISION | flag OFF |

## 3. Infrastructure items checked
| Item | Result |
|---|---|
| `APP_DEBUG`/`APP_ENV` defaults | code defaults safe (production/false). `.env.example` is dev-style on purpose; checklist demands production values. **LOG_LEVEL defaults to `debug`**: OPEN-DECISION/ops, set `warning` (documented, `.env.example` hint) |
| Reverb origins | see P2-004 |
| `SANCTUM_STATEFUL_DOMAINS`, session cookie | SPA uses bearer tokens; session cookie `http_only=true`, `same_site=lax`; `secure` unset (null) so it follows the request: set `SESSION_SECURE_COOKIE=true` on staging (documented). Sanctum token `expiration` is null (tokens live until logout): OPEN-DECISION |
| Security headers | none existed. ADDED `SecurityHeaders` middleware (global): nosniff, X-Frame-Options DENY, Referrer-Policy, Permissions-Policy, HSTS on HTTPS only. CSP intentionally not added (API only). `B5InfraSecurityHeadersTest` |
| File storage | all user files use the explicit `private` disk (`storage/app/private`, no `url`, no visibility); admin certificate/proof use `local`; no public listing; book downloads are 30-minute signed routes (`BookController` :124) or S3 `temporaryUrl`. `public` disk exists but no upload writes to it. `Book::getDownloadUrl()` calls `Storage::disk('private')->url()` on a disk with no URL: unused dead code, report only. S3 keys are blank placeholders (no code uses S3) |
| Upload limits | lectures: chunked 5 MB parts (auto-capped by PHP), max 150 MB (`LECTURE_MAX_UPLOAD_SIZE`); books 100 MB (`StoreBookRequest` `max:102400`). nginx `client_max_body_size` and PHP `post_max_size` must cover these (checklist D) |
| Rate limits | global `throttle:60,1` per user/IP; `lecture-uploads` 10/min; `lecture-chunks` 600/min; `ai-interactive` 10/min; student verification, support reports, forum reports 10/min. Login had only the global 60/min per IP: ADDED `auth-login` 10/min per email+IP. Register / forgot-password still only the global limit (OPEN-CODE, not tightened because E2E suites register many users from one IP) |
| Queue / scheduler | `php artisan schedule:list`: `calendar:sync` */15, `lectures:prune-uploads` hourly. No gap that blocks release. Optional hygiene (not added, not proven necessary): `auth:clear-resets` daily for expired reset tokens, `queue:prune-failed --hours=168` |
| CRM EmailService | key blank => skipped with a warning; failures caught and logged (`EmailService.php` 24-70) so requests never break; `TALIMI_EMAIL_QUEUE` flag default false; covered by `NotificationEmailTest` |
| CORS | env-driven; `B5InfraProductionDefaultsTest` proves production list has no localhost/wildcard |
| Seeders | **NEW finding, FIXED**: `db:seed` (README step) created `demo@talimi.app`/`password`, `mentor@talimi.app`/`password` and `admin@talimi.co`/`Admin@12345` in any environment. Now demo seeders are skipped in production and the admin needs `ADMIN_SEED_PASSWORD`. `B5InfraSeederSafetyTest` |
| Capacitor | `server.url` production beta, `loggingBehavior: debug`: proposal only |

## 4. Migrations: verification (all on disposable copies)
- Fresh `migrate` on an empty sqlite file: 56 migrations, all DONE, 0 pending.
- Real-data DB copy (the worktree's dev DB): `migrate:rollback --step=3`, then seeded legacy-state data (5 `mentor_sessions` in pending/upcoming/cancelled/declined/completed, a `forum_reports` row, a user with `google_id`), then `migrate`: backfilled `slot_lock` only for pending/upcoming (cancelled/declined/completed NULL); all rows kept.
- Rollback one step and re-migrate (steps 1, 2, 3, plus the combined `--step=3`): all passed, rows and Google id kept. Rebooked-slot scenario (duplicate `(mentor_profile_id, scheduled_at)`): rollback of slot_lock succeeds, old unique index correctly NOT recreated, re-migrate succeeds.
- BUG found and fixed: before this change `migrate:rollback` followed by `migrate` FAILED at `drop index "mentor_slot_unique"` because `down()` never restored it. `up()` now checks `Schema::hasColumn/hasIndex`; `down()` restores the old index when no duplicates exist. Tests: `B5InfraMigrationRerunTest` (3).
- Longest index name 56 chars, longest FK name 56 (limit 64). The `down()` of the forum migration drops an index by column list (generated name `forum_reports_user_id_target_type_target_id_index`, 49 chars).

### MySQL 8 static review (UNVERIFIED, no server available)
| Point | Assessment |
|---|---|
| Index/FK name length <= 64 | OK (max 56) |
| `mentor_live_slot_unique` created BEFORE `mentor_slot_unique` is dropped | OK: MySQL error 1553 (index needed by FK) cannot occur; the plain index `(mentor_profile_id, scheduled_at)` also exists and serves the FK on rollback |
| Unique + nullable | MySQL allows many NULLs in a unique index: dead bookings release the slot as intended |
| Key size | `bigint + varchar(32)` utf8mb4 = 136 bytes, fine |
| Backfill | portable (`chunkById`, per-row update, Carbon formatting). Assumes `scheduled_at` is read as UTC: requires MySQL/session `time_zone = +00:00` (`config/database.php` mysql has no `timezone` key). Check before migrating |
| `->change()` | only in the 2026-09 migrations (string/default changes; Laravel 13 `change()` is native, full definitions are given); enum -> string is lossless |
| `dropColumn` with indexes/FKs | quiz migration drops the FK before the column; others drop plain columns; OK |
| `down()` `havingRaw('count(*) > 1')`, `exists()` | standard SQL |
| JSON columns | no JSON defaults (MySQL forbids them) |
| `Schema::hasIndex` | available in Laravel 13; uses `information_schema` on MySQL |
| DDL is non-transactional on MySQL | a failure mid-migration leaves a partial state; that is why `up()` is now idempotent: fix the cause and re-run `migrate` |

Exact staging commands are in `deployment-instructions.md` sections 0, 4 and 3 of `rollback-plan.md`.
