# MySQL 8.4 migration rehearsal (2026-12-03)

Environment: temporary Docker container `mysql:8.4` (server 8.4.13) bound to 127.0.0.1:33084, removed afterwards. Data: SYNTHETIC (no staging/production data
was copied or touched; the staging database was never connected). Baseline = every migration before `2026_12_03_*` applied on MySQL, then seeded with
2 users, plans, 1 active subscription, 5 lectures, 250 `ai_requests`, one saved 15 % `commission_settings` row, one mentor profile.

| Step | Result |
| --- | --- |
| Baseline schema + seed | OK (`ai_requests`: 250 rows, sum(tokens)=281375, md5 over all columns = 3d2991cd…) |
| Apply 5 new migrations (`100000`…`100400`) | OK. ai_requests identical (same count/sum/max id/md5); new columns default `provider=unknown`, `status=success`, `cost_status=unknown`, `cost_micros` NULL (no cost back-filled) |
| Subject seed | 10 categories, 102 subjects, all with Arabic and Hebrew names |
| Commission policy | latest row = labeled 5 % policy row; the old 15 % row kept (history 2 rows) |
| Subscription | existing row intact, `cancel_requested_at` NULL |
| `migrate:rollback --step=5` | OK: new tables/columns removed, `ai_requests` identical again (same md5), commission history row count unchanged (history is append-only by design) |
| Re-apply | OK; policy migration idempotent (no third commission row); ai_requests identical |
| Down migrations of 4 earlier-applied new migrations (baseline setup) | OK |
| PHPUnit on MySQL 8.4 (SubjectCatalog, AdminExpenses, SessionMaterial, Billing, AdminCommission, CheckoutCalculator, ChatMessagePackage, PendingRatings) | 39/39 passed (fresh `RefreshDatabase` schema of all migrations, 96 tables) |

Not covered: a real sanitized copy of staging data (none was provided), MySQL replication/lock behaviour under load, staging's actual MySQL minor version.
Pre-deploy requirement stays: backup the staging database first; rerun this sequence on the sanitized staging copy if the owner wants a data-true rehearsal.
