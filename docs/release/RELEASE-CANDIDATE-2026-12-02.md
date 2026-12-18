# Release candidate — 2026-12-02 (NOT committed, NOT deployed; needs owner approval)

Base: `fa207541` (currently deployed on staging, backend + Vercel).

## Changes (all local, uncommitted)
| File | Change | Why (live evidence) |
|---|---|---|
| `frontend/src/routes/pricing.tsx` | verified-student note prefixes `$` | Browser (EN + AR): "Verified students pay 20/mo" had no currency symbol |
| `backend/app/Services/LectureRetry.php` | retry is allowed for PDF/text lectures (`document_path`) | Admin > Processing showed a failed `notes.pdf` refused with "original recording is no longer available" |
| `backend/app/Integrations/Guide/UrlContext.php` | loopback `REVERB_HOST` is replaced by the API public host in guide values (`VITE_REVERB_HOST`, WebSocket URL) | Admin > Reverb copyable value showed `127.0.0.1` |
| `backend/tests/Feature/LectureRetryTest.php`, `backend/tests/Unit/UrlContextReverbHostTest.php` | focused tests (+2, +2) | |
| `e2e/live/s01,s04,s07` + `e2e/live/merge-trackers.py` | corrected live scripts, tracker merge tool | test-side bugs only |

Migrations: none. New env vars: none. Config changes: none.

## Deploy order (owner)
1. Backend first (existing `Deploy-Backend.ps1` flow; it keeps the queue worker state). 2. Frontend (Vercel `staging` branch redeploy).
3. After deploy, re-verify in the real browser: pricing note shows `$20/mo` (EN/AR/HE); Admin > Integrations > Reverb shows the public host; retry a failed PDF lecture (needs Gemini available).

## Not part of this release (owner / client / provider action)
Gemini capacity/quota (HTTP 503 and daily-quota 429), Google consent, Green API + WebXceed rotation, SPF/DKIM DNS records, `TALIMI_CONTACT_TO` + e-mail provider decision, final commission rates, Scheduler approval.

---

## Addendum 2026-12-03: client decisions N-01…N-10 (supersedes "no migrations / no env" above)

**Status: built and tested LOCALLY only. Nothing committed, pushed or deployed.** Needs owner approval.

### Backend (deploy first)
- New migrations (all additive, run in order): `2026_12_03_100000_create_subject_catalog` (creates tables AND seeds 10 categories / 102 subjects with EN/AR/HE, idempotent),
  `2026_12_03_100100_ai_usage_cost_tracking` (extra columns on `ai_requests`, `ai_pricing_rates`, `infrastructure_expenses`; existing rows keep their data, cost stays unknown),
  `2026_12_03_100200_create_session_materials`, `2026_12_03_100300_subscription_cancellation`, `2026_12_03_100400_apply_confirmed_commission_policy` (appends a labeled 5 % commission history row ONLY if the latest saved setting is a different percentage; run last).
  Verified by migrating a COPY of the local SQLite database; MySQL (staging) migration must be run once on a backup-protected database before go-live.
- New config `config/billing.php`; changed default in `config/commission.php` (5 %).
- Optional env vars (all have safe defaults): `BILLING_VAT_RATE_BPS` (1800), `BILLING_VAT_MODE` (exclusive, PROVISIONAL), `BILLING_VAT_ON_PROCESSING_FEE` (false, PROVISIONAL),
  `BILLING_PROCESSING_FEE_BPS` / `BILLING_PROCESSING_FEE_FIXED_MINOR` (0 until a gateway fee schedule exists), `BILLING_ACCESS_AFTER_CANCEL` (until_period_end, PROVISIONAL), `COMMISSION_PERCENTAGE_RATE` (0.05).
- Check before/after deploy: an admin-saved commission setting in the staging database OVERRIDES the new 5 % default (Admin > Orders > Commission shows "default" vs "admin" source).
- Run `php artisan config:clear` / reload PHP after deploy (existing process); restart only the project queue worker, never IIS globally.

### Frontend (deploy second)
- New routes `/admin/expenses`, `/admin/subjects`; changed pages: mentor settings, mentor/student sessions, dashboards, checkout, profile settings, pricing (currency symbol fix), chat-offer label. `routeTree.gen.ts` regenerated. No new VITE_* variables.

### Rollback
- Frontend: redeploy previous Vercel build. Backend: restore the pre-deploy database backup if a migration must be reverted (`down()` exists for each, but data in the new tables would be lost); the code is backward compatible with the old frontend.

### Still external / owner (not blockers for this release)
- Official AI rates must be entered by an admin (Admin > Expenses); until then every cost shows "Unknown".
- Zoom credentials/webhook (materials are manual links only), Gemini quota/tier, SMTP inbox/spam proof, Google OAuth consent, WhatsApp token rotation, payment gateway, paid-plan prices, FX source, VAT treatment, entitlement after cancellation.

### Post-deploy re-verification (staging)
`node e2e/live` s01–s13 plus a browser pass of: Expenses, Subjects (EN/AR/HE), materials share/revoke, rating prompt, checkout breakdown, subscription cancel.

### Added in the readiness pass
- Provider-chosen currency (USD/ILS) is stored on payment offers (`chat_offers.currency`, existing column: no schema change). Quote/breakdown responses are flagged `provisional`.
- Admin commission API exposes `differs_from_confirmed_policy`; the Orders page warns when it is true.
- Official AI rate entries (not inserted): `audit/remediation/live-acceptance-2026-12-02/ai-official-rates-2026-12-03.csv` (+ `.md` with caveats). Models without a published price stay Unknown.
- **MySQL 8.4 rehearsal DONE on synthetic data** (container 8.4.13): apply, rollback --step=5 and reapply all pass, `ai_requests` unchanged (md5 identical), 39/39 new-feature tests pass on MySQL. Evidence: `audit/remediation/live-acceptance-2026-12-02/mysql-8.4-migration-rehearsal-2026-12-03.md`. A rehearsal on a sanitized copy of real staging data was not possible (none provided); a database backup before deploy remains mandatory.
- New env vars: none required (all `BILLING_*` and `COMMISSION_PERCENTAGE_RATE` have defaults).
