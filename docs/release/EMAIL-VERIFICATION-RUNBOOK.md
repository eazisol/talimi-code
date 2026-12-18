# Email verification runbook (#65) — prepared 2026-11-27

Status: **PREPARED, NOT VERIFIED LIVE.** Nothing here was sent to a real mailbox. Automated tests use `Http::fake`.

Test mailbox: `talimi.info@gmail.com` (authorized by the client). Access to this mailbox is **not assumed**: the account holder
reads the inbox and reports results. Never write its password anywhere (chat, repo, tickets, logs).

## What is checked
| # | Mail | Trigger | Expected |
|---|------|---------|----------|
| 1 | Password reset | `/forgot-password` with the test address | one mail, working link on the environment's `FRONTEND_URL` |
| 2 | Transactional | register / email-verify / booking confirmation | one mail each, correct language (EN/AR/HE), RTL for AR/HE |
| 3 | Notification mail | any notification with mail channel enabled | one mail, unsubscribe/prefs respected |
| 4 | Provider path | SMTP and WebXceed (Admin > Integrations) | each passes its connection test; send goes via the active one only |

## Preconditions (server side, by an authorized admin)
1. Credentials entered only in **Admin > Integrations** (SMTP / WebXceed tabs), never in the repo or chat.
2. Run the non-billing check: `php artisan integrations:health smtp` and `... webxceed` (records health, no mail sent).
3. `FRONTEND_URL` is the environment's own address (staging `https://staging.talimi.co`, production `https://www.talimi.co`).
4. Queue worker running (mail jobs are queued). Scheduler stays **off**.

## Steps
1. `php artisan talimi:test-email talimi.info@gmail.com` and record the command result.
2. Trigger #1–#3 from the UI with the test address; note time and request.
3. The account holder confirms receipt, folder (inbox/spam), sender, link target, language/RTL.
4. In Gmail "Show original" the holder reports SPF / DKIM / DMARC results. **Do not assume they pass**; record what is shown.
5. Record results below; only then mark the item "live verified".

## Result sheet (fill in; leave blank until observed)
| Check | Date | Result | Evidence | By |
|-------|------|--------|----------|----|
| talimi:test-email | | | | |
| Password reset | | | | |
| Transactional | | | | |
| Notification | | | | |
| SPF / DKIM / DMARC | | | | |

## Open items
- SPF/DKIM/DMARC DNS records for the sending domain: **unknown**, client/DNS owner to confirm.
- Deliverability to Gmail: unverified until the sheet above is filled.
