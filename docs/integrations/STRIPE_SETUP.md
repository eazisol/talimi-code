# Stripe setup (separate test and live environments; live stays disabled)

Owner-approved scope 2026-12-11. Stripe is the 14th registered provider (`StripeProvider`), managed only in **Admin > Integrations > Stripe**.
**Live payments are disabled**: a live key (`sk_live_…`) is refused by the code until the owner switches on **Platform Settings > Allow LIVE Stripe payments**.

## What it does
- Stripe **Checkout** (hosted by Stripe; Talimi never sees a card number) for student subscriptions (monthly / annual, USD / ILS) and for booked provider sessions.
- Amounts come only from the existing `CheckoutCalculator` (VAT, processing fee, commission, rounding) and are frozen in `orders.pricing_snapshot`. The browser sends only ids (plan, period, currency).
- Signed webhooks, idempotent by Stripe event id; paid amount and currency must equal the frozen order before anything is granted.
- Failure, expiry, cancel and retry (same frozen amounts); renewals (`invoice.paid`), failed renewals (`past_due`), upgrade / downgrade, cancel at period end (never a refund).
- Full and partial refunds by an administrator (policy recommendation from `RefundCalculator`, administrator decides), commission reversal and provider clawback in a ledger.
- Buyer: payment history, Stripe receipt link, printable invoice. Admin: transactions, filters, report, CSV, refund, payout-readiness checklist. Provider: own earnings ledger.

## Two environments (2026-12-11)
Admin > Integrations > Stripe has a **Test mode / Live mode** panel. Each environment has its OWN encrypted publishable key, secret key and webhook signing secret,
its own status (credentials saved, connection verified, signed webhook received), its own webhook endpoint (copy button) and its own *Test connection* /
*Verify webhook* buttons. *Environment for new payments* (`active_mode`) is **test** by default.
- Test and live never mix: an order, subscription, customer (`users.stripe_customer_id` = test, `stripe_customer_id_live` = live), refund and webhook event only ever touch objects of its own environment.
  An existing order/subscription keeps its original environment: refunds, cancellations and plan changes use that environment's key, even when the other one is selected.
- Live can take payments only when ALL of these hold: Platform Setting *Allow LIVE Stripe payments* is on (owner, with confirmation), the live credentials are saved and active, the *live* connection check passed for the CURRENT key,
  and a correctly signed LIVE webhook was received for the CURRENT signing secret. Changing a key or secret invalidates its verification. If live is selected but not ready, checkout is unavailable; it never falls back to test.
- Admin report, order list, billing history and the order dialog mark every payment **Test** or **Live**; the report never adds the two together.

## Credentials (Admin > Integrations > Stripe)
| Field | Where | Notes |
|---|---|---|
| Test / Live secret key | Stripe Dashboard (matching mode) > Developers > API keys | `sk_test_…`/`rk_test_…` in the test fields, `sk_live_…`/`rk_live_…` in the live fields (a key of the wrong mode is refused by the form) (write: Checkout Sessions, Customers, Refunds, Subscriptions, Products; read: Balance). Encrypted, write-only. |
| Test / Live publishable key | same page | optional, `pk_test_…` / `pk_live_…` |
| Test / Live webhook signing secret | Developers > Webhooks > your endpoint (create one per mode) > Signing secret | `whsec_…`, issued by Stripe, never revealed after saving. Test and live endpoints have DIFFERENT secrets |
| Card statement text | your choice, max 22 characters | optional |

Webhook endpoint URL (shown in the guide, resolved from `APP_URL`): `{APP_URL}/api/v1/webhooks/stripe`.
Events: `checkout.session.completed`, `checkout.session.expired`, `checkout.session.async_payment_succeeded`, `checkout.session.async_payment_failed`,
`payment_intent.payment_failed`, `invoice.paid`, `invoice.payment_failed`, `customer.subscription.updated`, `customer.subscription.deleted`,
`charge.refunded`, `refund.updated`, `charge.dispute.created`, `account.updated` (Connect account status; harmless while payouts are off).

## Steps
1. Stripe Dashboard in **Test mode**: copy the secret (and publishable) key; add the webhook endpoint with the events above; reveal its signing secret.
2. Admin > Integrations > Stripe: enter the keys, **Save as pending**, enter the signing secret, save.
3. Run **Test connection**, then the functional tests: *Create and expire a test Checkout page*, *Verify webhook signature handling*.
4. Pay a test subscription as a student with card `4242 4242 4242 4242` (any future date / CVC), then run *Check the last Stripe webhook receipt*.
5. Activate. Nothing activates automatically. Prices must exist for every plan in Admin > Plans (USD and ILS, monthly; annual uses the plan's annual discount).
6. Admin > Platform Settings > Payments: periods, proration, downgrade timing, session payments, session currency, checkout expiry, payout hold days, invoice prefix.

TLS: outgoing calls always verify certificates. On Windows PHP without `curl.cainfo`, set `INTEGRATIONS_CA_BUNDLE` in `backend/.env` to a CA bundle file (for example `cacert.pem`) or set `curl.cainfo` and `openssl.cafile` in `php.ini`. Never disable verification.

Deployment note: no restart is needed (runtime-resolved). Run `php artisan migrate` (migration `2026_12_11_100000_stripe_payments` and `2026_12_11_100100_stripe_environments` (additive: customer per environment, `subscriptions.stripe_mode`, `stripe_verifications`, `plans.audience`, `orders.chat_offer_id`; both rehearsed on isolated MySQL 8.4); it changes `orders.plan_id` to nullable and `orders.status` to a string, so rehearse on MySQL first) and `php artisan settings:seed`.
No queue worker or Scheduler is required by this slice (webhooks are processed inline). Keep live keys out of the repo and chat.

## Test cards (Stripe test mode)
`4242 4242 4242 4242` success · `4000 0000 0000 9995` declined (insufficient funds) · `4000 0025 0000 3155` requires 3-D Secure.

## Before live payments (owner / client, NOT done)
- A Stripe account whose **business country is supported by Stripe**. Public sources indicate Israel is not on Stripe's general business list; confirm the legal-entity country with Stripe. This decides whether ILS can be charged and settled.
- Stripe business verification (KYC) and a settlement bank account; live keys; a live webhook endpoint and signing secret.
- Accounting decisions (all flagged `provisional`): VAT inclusive/exclusive, VAT on commission and processing fee, processing-fee schedule, FX source, entitlement after cancellation.
- Then the owner switches on *Allow LIVE Stripe payments*. Until then every live key and live webhook event is refused / ignored.

## Provider payouts (Stripe Connect): architecture only
Earnings are recorded in `provider_ledger_entries` (earning, commission, refund clawback) with a hold period (default 7 days). `provider_payout_accounts` is the place for a
future Connect account. **No transfer is created while `payments.payouts_enabled` is off (the default)**; the Connect code (`ProviderPayoutService`: onboarding link, `account.updated` sync, one idempotent transfer per provider/currency) is prepared and mocked-tested only, per environment (`provider_payout_accounts.stripe_mode`). Connect eligibility (platform country, recipient countries, KYC of each provider, ILS payouts,
tax reporting and the provider agreement) is listed in Admin > Orders > "Provider earnings and payouts" and needs owner decisions.

## Chat packages and provider plans (2026-12-11)
- An accepted payment offer in a chat can be paid by the student (*Pay now*, Platform Setting *Students can pay accepted chat payment offers by card*). A verified payment activates the message package and books the provider earning; a full refund cancels the package. **No message is counted or limited automatically**: the counting rule is still an open client decision.
- A plan marked *for providers* (Admin > Plans) is bought by providers only (Mentor > Earnings), never listed to students; paying sets the provider plan active and it ends with the subscription. Prices are whatever the administrator entered; none are invented.

## Not included (recorded, not built)
- Stripe Tax, coupons / promotion codes, Customer Portal configuration beyond the default, payouts.

## Release facts (2026-12-11)
- Pending migrations on staging: exactly `2026_12_11_100000_stripe_payments` and `2026_12_11_100100_stripe_environments`. Both are idempotent; `migrate:rollback` is a deliberate no-op, so the real rollback is the pre-deployment database backup.
- Connect payouts: a transfer first books a `pending` payout row (reserving the balance), then calls Stripe with that row's key; ambiguous failures keep the row and a retry reuses key and amount; a definite 4xx marks it `failed`. Full details: `docs/release/STAGING-RELEASE-STRIPE-2026-12-11.md` section 10.
