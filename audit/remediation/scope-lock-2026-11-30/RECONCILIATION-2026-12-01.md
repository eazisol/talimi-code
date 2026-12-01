# Reconciliation 2026-12-01 (updated: functional testing gaps closed locally)

Nothing here is committed, deployed or live-verified. "Local" = focused tests on a disposable database with mocked providers (optional local Reverb with `E2E_REVERB=1`).

| Tracker | Rows | Development | Local evidence | Open independently achievable work |
| --- | --- | --- | --- | --- |
| Original 70 | 68 in scope (#64 and #70 excluded) | 47 Complete + 7 Complete (dev; live/external remaining) + 4 Complete (local) + 7 Blocked + 2 Needs Live Test + 1 Partial + 2 Excluded | per-row specs + focused suites (see progress file) | 0 |
| Four modules | 42 rows (M1 10, M2 8, M3 9, M4 15) | 18 Implemented + 20 Implemented locally + 1 Pending client (M2-07) + 1 Excluded (M2-08) + 1 Fix ready (M3-04) + 1 Needs Scheduler (M4-05) | focused suites | 0 |
| Client QA (125 + LP-DESIGN = 126 rows) | see client-qa-tracker-2026-12-01.csv | 58 Already fixed locally; 32 Client dependency; 33 New scope; 2 Live verification pending; **1 Pending client confirmation (B-30)** | phpunit + dec1 browser specs | 0 |
| Integrations (12) | integration-tracker-2026-12-01.csv | guides EN/AR/HE, nine-state status, functional tests incl. Drive **import_file**, WhatsApp **summary_generation**, Reverb **websocket** (nonce + no polling) | IntegrationGuideTest, IntegrationTranslationTest, IntegrationFunctionalTest, IntegrationBrowserFunctionalTest, dec1-new-ui / dec1-functional / dec1-reverb | 0 (live proof needs access below) |

## Exact remaining access issues (do not request new credentials unnecessarily)

Google OAuth / Calendar / Drive were previously configured on staging (client, redirect URI, Calendar API, Drive API). **Remaining issue:** the QA Google account (`the QA mailbox`) has not completed consent with Drive/Calendar scopes. No new Google Cloud client is required.

Reverb credentials and Vercel `VITE_REVERB_*` were previously set. **Remaining issue:** the Reverb Windows process is not enabled on staging and IIS does not proxy `/app` + `/apps` to `127.0.0.1:8081` (see `docs/release/REVERB-STAGING-FIX.md`). Plus the LB-04 frontend transport fix (`enabledTransports: ["ws","wss"]`) still needs deploy. No new Reverb app credentials are required.

WhatsApp: rotate the chat-exposed Green API token; enter the new token in Admin > Integrations; authorize instance; approve a test group with messages. SMTP/WebXceed: mailbox (C-02). AWS: not used by the app yet. Payments: no gateway approved.

## B-30

Earnings classification labels (Pending vs Expected) stay **pending client confirmation**. Unpaid amounts are never represented as `available` / `lifetime` (received payments).

Migrations: 10 new (2026_11_30_100000..100400, 2026_12_01_100000..100400); 92 files in total. No migration was added by the functional testing center.
