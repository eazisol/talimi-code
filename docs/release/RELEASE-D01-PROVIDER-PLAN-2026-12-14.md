# Release D-01: provider plans are purchasable only by providers (2026-12-14)

Written for: the project owner who deploys by hand. **Nothing here has been committed, pushed or deployed.**

Owner decision (2026-12-14, in chat): D-01 is approved. Provider plans must be purchasable only by providers; existing subscriptions and financial records stay untouched. Marketing visibility of a provider plan on the public pricing page is a separate matter from who may buy it.

## 1. The defect

The seeded plan `provider` ("Service provider", USD 49.99) was stored with `audience = student`. On staging a student could create a checkout for it, while a provider was refused with `PLAN_NOT_FOR_YOU`, so no provider could buy the plan that makes them listed. Found live on 2026-12-14 (order 3 was created by a QA student and cancelled).

## 2. The change

| Piece | What it does |
| --- | --- |
| `backend/database/migrations/2026_12_14_100000_provider_plan_audience_backfill.php` | Data only. `UPDATE plans SET audience='provider' WHERE code='provider' AND audience='student'`, guarded by `Schema::hasColumn`. Idempotent. `down()` is empty on purpose (rollback is the database backup, like the other Stripe migrations). |
| `backend/database/seeders/PlanSeeder.php` | The `provider` entry now carries `audience => provider` so a fresh database is correct. |
| `backend/tests/Feature/StripePaymentsTest.php` | New test: the seeded provider plan is a provider plan, and running the backfill on an old row fixes it. Class result 33/33, 284 assertions. |

Not touched: `plans` columns, prices, other plans, `subscriptions`, `orders`, `payments`, `refunds`, users, Stripe objects, settings, environment.

## 3. Verification already done

| Check | Result |
| --- | --- |
| SQLite, `StripePaymentsTest` | 33/33 pass |
| Disposable MySQL 8.4.13 (local Docker, port 33306, removed afterwards): fresh `migrate` then `PlanSeeder` | all migrations incl. this one DONE; provider plan = `provider` |
| Same MySQL: set the provider row back to `student` (old staging state), delete only this migration's row from `migrations`, `migrate --pretend` then `migrate` | row 3 `provider` becomes `provider`; plans 1 and 2 (free, student) **byte-identical** before and after (full `SELECT *` compared) |
| Same MySQL: run the migration a second time | no change (idempotent) |
| Same MySQL: `migrate:rollback --step=1` | no-op by design, plan stays `provider` |
| Look-alike codes (e.g. `provider-lite`) | **not exercised on MySQL**: the insert failed on a NOT NULL column and I did not repeat it. The statement is an exact `code = 'provider'` match, so a different code cannot be matched |
| Rows with subscriptions/orders | the disposable DB had none; the statement does not reference those tables. Not exercised with data |

## 4. Public pricing page (separate from purchase eligibility)

`PlanController` lists plans by `audience`: the public pricing page asks for `student` plans, `?audience=provider` returns provider plans, and providers buy through `ProviderPlanCard` on the earnings page. After the fix the "Service provider" plan no longer appears **in the student list**, which is correct (students must not be offered it). Whether it should be marketed on the public page is an owner decision; a "For service providers" block that reads `?audience=provider` would be a small, separate UI change that this release does **not** include.

## 5. Exact changed files for the commit

Required for D-01:

- `backend/database/migrations/2026_12_14_100000_provider_plan_audience_backfill.php` (new)
- `backend/database/seeders/PlanSeeder.php`
- `backend/tests/Feature/StripePaymentsTest.php`

Phase 3 tooling and records (safe, no runtime effect on staging):

- `e2e/live/lib.mjs`, `e2e/live/p3-stripe.mjs`, `e2e/live/p3-sweep.mjs`, `e2e/live/p3-ws.mjs`
- `deploy/windows/Measure-Capacity.ps1` (read-only measurement tool, not run)
- `docs/qa/*` (live acceptance report, client feedback tracker and analysis, AI quality plan, capacity assessment)
- `docs/release/RELEASE-D01-PROVIDER-PLAN-2026-12-14.md`
- `docs/PROJECT_MEMORY.md`, `docs/TALIMI_PROJECT_PROGRESS.md`, `docs/Talimi_Project_Status.xlsx`, `AGENTS.md`
- `scratch/build-feedback-tracker.py` (generator of the tracker CSV; optional)

Do **not** commit: `feedbacks.zip` (client material, contains a lecture recording and a transcript-derived edition), `e2e/live/.work/` (QA accounts, gitignored), anything under `audit/` (gitignored).

## 6. Migration allowlist

Only `2026_12_14_100000_provider_plan_audience_backfill`. No other migration is pending against the deployed `a8dd7c1`. No `.env` change. No restart beyond the normal deployment.

## 7. Suggested commit message

```
fix(payments): seeded Service provider plan is a provider plan (audience backfill)

Phase 3 live acceptance found that the seeded "provider" plan carried audience=student:
students could start its checkout and providers were refused. Backfill + seeder fix + test.
Adds Phase 3 live-acceptance tooling and records and a read-only capacity measurement script.

Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
```

## 8. After deployment (owner or a person with the QA accounts)

1. `php artisan migrate --force` (only the one migration runs). Confirm `SELECT code,audience FROM plans` shows `provider / provider`.
2. From the repository, `cd e2e/live && node p3-stripe.mjs`: expected now: the provider quotes the provider plan, the student is refused (`PLAN_NOT_FOR_YOU`), ST-LIVE-09 runs.
3. **A person** (not an automated agent) completes the hosted Stripe **test-mode** card entry (paid, declined, expiry) for the provider plan. I cannot enter card details.
4. In Admin, confirm the QA provider has an active provider plan (this also clears D-02), then retest: marketplace listing, booking, session payment, chat-offer payment, refund by an administrator. These are listed as `AWAITING_DEPLOYMENT` in the Phase 3 report; **none has been run**.

## 9. GO / NO-GO

| Gate | Verdict |
| --- | --- |
| D-01 on staging | **GO** (data-only, idempotent, MySQL-verified, other rows unchanged) |
| Stripe TEST (rest of the flow) | GO for staging; the paid/declined/expiry scenarios need a person |
| Stripe LIVE | **NO-GO** (owner switch not set, live credentials/webhook not configured, unchanged) |
| Connect payouts | **NO-GO** (payouts disabled by design) |
| Production | **NO-GO** while the open gates in the Phase 3 report remain |
