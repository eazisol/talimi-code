# Stripe staging release closure - 2026-12-11 (owner performs commit, push and deployment)

Status: **closed for owner approval. Nothing here was committed, pushed, deployed or activated by the author.** Live payments and Connect transfers stay OFF.
Baseline: the staging SHA already deployed, `ed9f744e833ecf92ba8c319b062dcb4c9a039d26` ("docs: add Dec 11 staging release brief"). `git diff ed9f744 HEAD` is empty (HEAD `767f780` only touched `.gitignore`), so every working-tree change below is NEW relative to staging.
Scope: Stripe slice only (owner-approved). The 10 migrations of `STAGING-RELEASE-2026-12-11.md` are ALREADY deployed; this release adds exactly 2.

## 1. Evidence, split by kind (nothing is counted twice)

| Kind | What | Result |
|---|---|---|
| Implemented | Test/Live environments S-01..S-21, Connect payout preparation S-25 (transfers disabled) | code present, section 3 |
| Locally tested (mocked Stripe, SQLite) | `StripePaymentsTest` | **32/32**, 277 assertions (2026-12-11, final) |
| Locally tested | `tests/Feature/Integrations` + `PlatformSettings*` | **106/106** |
| Locally tested | `--filter="Billing\|PaymentSecurity\|ChatOffer\|AdminPlan\|DecisionVerification"` | **38/38** |
| Build / types | `npx tsc --noEmit` | clean (exit 0) |
| Build / types | `npx vite build` (production) | succeeded (`.output/` is git-ignored) |
| Browser | `e2e/specs/stripe-payments.spec.ts` (mocked, 13 tests) | 13/13 on 2026-12-11 earlier; **not re-run in this closure** (no frontend change since) |
| MySQL 8.4 rehearsal (isolated Docker, now removed) | upgrade from the REAL staging schema (113 migrations of ed9f744 applied, sample users/plans/orders/subscriptions inserted), then the 2 Stripe migrations | passed, section 4 |
| MySQL concurrency (real DB, 6 parallel PHP processes, HTTP faked) | payout service | exactly one payout row, one amount, one idempotency key (section 5) |
| Real provider, Stripe TEST | key accepted, hosted Checkout session created and expired (2026-12-11, scratch DB, no money moved) | done once |
| Externally blocked | signed webhook from Stripe, paid hosted Checkout, any LIVE check, Connect onboarding/transfer | NOT DONE (section 9) |

Not run, on purpose: full backend suite, full Playwright. PHPUnit uses SQLite (phpunit.xml); MySQL evidence is the rehearsal scripts above only.

## 2. Verification map (what proves each required property)

| Property | Proof (all mocked unless stated) |
|---|---|
| Test/Live isolation | `an_event_only_touches_objects_of_its_own_environment_and_customers_never_cross`, `a_test_order_is_refunded_with_the_test_key_even_while_live_is_selected`, `the_admin_report_never_adds_test_and_live_money_together` |
| Live disabled by default | `checkout_is_unavailable_until_stripe_is_configured_and_live_keys_are_refused`, `each_environment_is_checked_and_verified_on_its_own_and_live_stays_blocked_until_approved`, `live_events_are_ignored_while_live_payments_are_disabled` |
| Wrong-environment key refused | `a_key_of_the_wrong_environment_is_refused_in_the_form_...` |
| Webhook security | signature self-test (good/wrong secret/changed body/stale), `unsigned_wrong_secret_stale_and_disabled_webhooks_are_rejected_without_side_effects` |
| Duplicate payment protection | `a_signed_completed_event_grants_the_subscription_once_and_a_replay_changes_nothing`, replayed session event books one ledger row, `a_paid_amount_that_differs_from_the_order_grants_nothing` |
| Subscription lifecycle | renewal / past_due / recovery, downgrade at next renewal, upgrade proration, cancel never refunds |
| Refunds | partial then full, failed Stripe refund changes nothing, admin only, idempotent |
| Permissions | only the booking student pays a session; history/invoices private; payouts view = own ledger only; onboarding = providers only |
| Connect payouts (disabled) | `connect_payouts_are_refused_while_disabled_and_nothing_is_sent_to_stripe`; with the owner switch on (mocked): onboarding link, status sync, ONE idempotent transfer, no second transfer, live event never touches a test account |

## 3. Changed files = files to commit

Everything below is uncommitted on branch `staging` and NEW compared with `ed9f744`. M = modified, A = new. Commit all of them (one logical Stripe commit, or the groups the owner prefers).

```
M AGENTS.md
M backend/.env.example
M backend/app/Http/Controllers/Api/V1/AdminController.php
A backend/app/Http/Controllers/Api/V1/AdminPaymentsController.php
M backend/app/Http/Controllers/Api/V1/AdminPlanController.php
M backend/app/Http/Controllers/Api/V1/BillingController.php
M backend/app/Http/Controllers/Api/V1/CheckoutController.php
A backend/app/Http/Controllers/Api/V1/MentorPayoutsController.php
M backend/app/Http/Controllers/Api/V1/PlanController.php
A backend/app/Http/Controllers/Api/V1/StripeWebhookController.php
M backend/app/Http/Resources/ChatOfferResource.php
M backend/app/Http/Resources/MentorSessionResource.php
M backend/app/Integrations/Guide/MessageCatalog.php
M backend/app/Integrations/Guide/ProviderGuides.php
A backend/app/Integrations/Guide/StripeEnvironmentMessages.php
A backend/app/Integrations/Guide/StripeMessages.php
M backend/app/Integrations/Guide/UrlContext.php
M backend/app/Integrations/Providers/AbstractProvider.php
M backend/app/Integrations/Providers/PaymentsProvider.php
A backend/app/Integrations/Providers/StripeProvider.php
M backend/app/Integrations/Security/EndpointGuard.php
M backend/app/Integrations/Services/IntegrationManager.php
M backend/app/Models/Order.php
A backend/app/Models/OrderRefund.php
M backend/app/Models/Plan.php
A backend/app/Models/ProviderLedgerEntry.php
A backend/app/Models/ProviderPayoutAccount.php
A backend/app/Models/StripeEvent.php
M backend/app/Models/Subscription.php
M backend/app/Models/User.php
M backend/app/Providers/IntegrationServiceProvider.php
M backend/app/Services/ChatPackageService.php
A backend/app/Services/Stripe/OrderPresenter.php
A backend/app/Services/Stripe/OrderRefundService.php
A backend/app/Services/Stripe/ProviderLedger.php
A backend/app/Services/Stripe/ProviderPayoutService.php
A backend/app/Services/Stripe/StripeApi.php
A backend/app/Services/Stripe/StripeApiException.php
A backend/app/Services/Stripe/StripeCheckoutService.php
A backend/app/Services/Stripe/StripeEnvironment.php
A backend/app/Services/Stripe/StripeEventProcessor.php
M backend/app/Settings/SettingsRegistry.php
M backend/config/billing.php
M backend/config/integrations.php
M backend/config/services.php
A backend/database/migrations/2026_12_11_100000_stripe_payments.php
A backend/database/migrations/2026_12_11_100100_stripe_environments.php
M backend/routes/api.php
M backend/tests/Feature/Integrations/IntegrationExtensibilityTest.php
M backend/tests/Feature/Integrations/IntegrationManagementTest.php
M backend/tests/Feature/Integrations/ZoomIntegrationTest.php
A backend/tests/Feature/StripePaymentsTest.php
M docs/PROJECT_MEMORY.md
M docs/TALIMI_PROJECT_PROGRESS.md
M docs/Talimi_Project_Status.xlsx
A docs/integrations/STRIPE_SETUP.md
M docs/release/STAGING-RELEASE-2026-12-11.md
A docs/release/STAGING-RELEASE-STRIPE-2026-12-11.md
A e2e/specs/stripe-payments.spec.ts
A frontend/src/components/admin/StripeTransactions.tsx
A frontend/src/components/admin/integrations/EnvironmentsPanel.tsx
M frontend/src/components/admin/integrations/IntegrationPanel.tsx
M frontend/src/components/admin/integrations/SchemaForm.tsx
M frontend/src/components/app/ChatOfferCard.tsx
A frontend/src/components/billing/BillingPanel.tsx
A frontend/src/components/billing/ModeBadge.tsx
A frontend/src/components/billing/PayForSession.tsx
A frontend/src/components/billing/ProviderPayoutsCard.tsx
A frontend/src/components/billing/ProviderPlanCard.tsx
M frontend/src/lib/i18n/admin-plans.ts
M frontend/src/lib/i18n/chat-offers.ts
A frontend/src/lib/i18n/integration-environments.ts
M frontend/src/lib/i18n/platform-settings-texts.ts
A frontend/src/lib/i18n/stripe-payments.ts
M frontend/src/lib/integrations-api.ts
M frontend/src/lib/offers-api.ts
M frontend/src/lib/sessions-api.ts
A frontend/src/lib/stripe-api.ts
M frontend/src/lib/student-api.ts
M frontend/src/routes/admin.orders.tsx
M frontend/src/routes/admin.plans.tsx
M frontend/src/routes/checkout.tsx
M frontend/src/routes/mentor.earnings.tsx
M frontend/src/routes/profile.settings.tsx
M frontend/src/routes/sessions.tsx
```

Reviewed and kept: every file is part of the Stripe slice, except two small related edits that are intentionally included: `backend/tests/Feature/Integrations/ZoomIntegrationTest.php`
(provider count 13 -> 14) and `docs/release/STAGING-RELEASE-2026-12-11.md` (the placeholder "see the progress file row" replaced by the real QA numbers: documentation only).
No old duplicate or abandoned code was found; the earlier `STAGING-RELEASE-STRIPE-2026-12-13.md` name was replaced by `...-2026-12-11.md`.

**Exclude from the commit:** `scratch/` (local helper `gen_stripe_messages.py`, untracked), `backend/.env`, `backend/storage`, `frontend/.output`, `frontend/.wrangler` (already ignored).
`/audit` is git-ignored by `.gitignore`: the tracker (`audit/remediation/stripe-2026-12-11/stripe-requirements-tracker.csv`) and `CLIENT-DECISIONS-OPEN.md` stay local records and are not part of the commit.
Credential scan of all files above: no real key, token or `whsec_` value (only prefixes in help text and fake fixtures such as `sk_test_abcdefgh12345678`).

## 4. Migrations and allowlist

**Migration allowlist for this deployment: exactly these 2, in this order.** The 10 migrations of the Dec-11 brief (up to `2026_12_10_100700_chat_meeting_reviews`) are already on staging and must NOT be listed or re-run.

| Order | Migration | Notes |
|---|---|---|
| 1 | `2026_12_11_100000_stripe_payments` | orders extended (status enum -> varchar(30), plan_id nullable, Stripe columns), users/subscriptions Stripe columns, tables `stripe_events`, `order_refunds`, `provider_ledger_entries`, `provider_payout_accounts` |
| 2 | `2026_12_11_100100_stripe_environments` | `users.stripe_customer_id_live`, `subscriptions.stripe_mode`, `stripe_verifications`, `plans.audience`, `orders.chat_offer_id`, `provider_payout_accounts.stripe_mode` + unique (user_id, stripe_mode) replacing unique(user_id), `provider_ledger_entries.stripe_transfer_id` |

(The files were renamed from `2026_12_12_/2026_12_13_` to the 2026-12-11 date; they were never deployed, so nothing refers to the old names on staging. A developer database that already ran the old names simply runs the renamed files; every step is guarded and finishes without error.)
After migrating run `php artisan settings:seed` (idempotent) so the new Platform Settings rows exist.

**Rehearsal on isolated MySQL 8.4.13 (2026-12-11)**
1. Staging schema reproduced: the 113 migrations of `ed9f744` applied (`git archive ed9f744`), then sample rows inserted (2 users, 2 plans, 3 orders with status `paid`/`canceled`/`failed`, 2 subscriptions).
2. `migrate:status --pending` listed exactly the 2 Stripe migrations; `migrate` applied both (about 2.5 s).
3. Data integrity after upgrade: the same 3 orders with statuses `paid,canceled,failed` and amounts 1000/2000/2000 (the enum column became `varchar(30)` without loss), the same 2 subscriptions, 2 users, 2 plans; new rows default to `kind=subscription`, `plans.audience=student`.
4. Indexes: `provider_payout_accounts` has unique `(user_id, stripe_mode)`; the old unique on `user_id` is gone; `stripe_account_id` stays unique.
5. Rollback (`migrate:rollback --step=2`): the down() methods are empty ON PURPOSE (financial history is never dropped); the migration rows are removed and the schema stays. **Reapply** originally would have failed on existing columns; both migrations are now idempotent (each step guarded by `hasColumn`/`hasTable`). Rollback + reapply was run twice: both DONE, data identical.
6. Interrupted-run simulation (MySQL DDL is not transactional): two new columns were dropped and the migration rows deleted; re-running finished the job and restored both columns.
7. A second `migrate` reports "Nothing to migrate".
Real rollback of Stripe schema is therefore by restoring the pre-deployment database backup, never by `migrate:rollback`.

## 5. Environment variables and CA bundle

Keys and webhook secrets are entered in **Admin > Integrations > Stripe** (encrypted, per environment). They are NOT environment variables. Optional fall-back names exist in `config/services.php`
(`STRIPE_TEST_*`, `STRIPE_LIVE_*`); leave them empty. Required for encryption: `INTEGRATIONS_ENCRYPTION_KEYS` (already part of the integration framework; without it saving a key fails with ENCRYPTION_UNAVAILABLE).

| Variable | Value | Why |
|---|---|---|
| `INTEGRATIONS_CA_BUNDLE` | absolute path to a PEM CA bundle (e.g. `C:/Talimi-Staging/ssl/cacert.pem`) | PHP on Windows has no default CA file; cURL error 60 otherwise. TLS verification is NEVER disabled. Alternative: set `curl.cainfo` in `php.ini`. Restart PHP/IIS app pool after changing |
| `STRIPE_ENABLED`, `STRIPE_MODE` | leave unset (defaults false / test); the Admin `active_mode` field decides | |

Steps: download `cacert.pem` (curl.se/ca/cacert.pem) to the server, set the variable in `backend/.env`, `php artisan config:clear` (or `config:cache`), restart the worker/app pool, then run Admin > Integrations > Stripe > Test connection.

## 6. Webhook URLs and events

Both environments use the SAME Talimi path; Stripe has one endpoint per mode in the Dashboard, each with its OWN signing secret. Talimi tells them apart by the event's `livemode` and verifies the signature
with that environment's secret only.

- Test: `https://api-staging.talimi.co/api/v1/webhooks/stripe` (Dashboard in **Test mode**; secret goes to "Test webhook signing secret").
- Live (later, owner only): the same URL, created in the Dashboard in **Live mode**; secret goes to "Live webhook signing secret". Live events are ignored until live is approved.
- The Admin > Integrations > Stripe environment panel shows the exact URL resolved from `APP_URL` with a copy button. Confirm it equals the line above before pasting it into Stripe.
- Events (select exactly these): `checkout.session.completed`, `checkout.session.expired`, `checkout.session.async_payment_succeeded`, `checkout.session.async_payment_failed`, `payment_intent.payment_failed`,
  `invoice.paid`, `invoice.payment_failed`, `customer.subscription.updated`, `customer.subscription.deleted`, `charge.refunded`, `refund.updated`, `charge.dispute.created`, `account.updated`
  (`account.updated` only matters once Connect payouts are enabled; it is harmless before).

## 7. Stripe Dashboard configuration (Test mode first)

1. Dashboard > toggle **Test mode**. Developers > API keys: copy the secret key (`sk_test_`) and publishable key (`pk_test_`). **Roll the keys that were pasted in chat on 2026-12-11 and use the new ones.**
2. Developers > Webhooks > Add endpoint: URL from section 6, events from section 6. Reveal the signing secret (`whsec_`).
3. Talimi Admin > Integrations > Stripe > **Test** tab: enter the keys, Save as pending, enter the signing secret, save; run Test connection, then Activate. Keep `active_mode` = test.
4. Customer portal: Settings > Billing > Customer portal > enable cancel subscription and payment-method update (used by the "Manage billing" button).
5. Do NOT enable the Live tab, "Allow LIVE Stripe payments", or Connect now.

## 8. Real test-payment verification checklist (staging, test mode, performed by a person)

Evidence for each line must be the Stripe Dashboard event id or the Admin screen, recorded in the progress file. Mocked tests are never written here.

- [ ] Admin > Integrations > Stripe shows Test connection **passed**; Live tab shows the blockers (not approved, no credentials).
- [ ] Functional test "Verify webhook" in Admin: Stripe Dashboard > Send test webhook (or a real event) produces a signed delivery; Admin shows the webhook as verified for TEST.
- [ ] A student starts a subscription checkout (`/pricing` > plan); the hosted page shows the frozen total in USD or ILS.
- [ ] On Stripe's page a person enters the Stripe test card `4242 4242 4242 4242` (any future expiry, any CVC). (Not done by Claude.)
- [ ] Webhook `checkout.session.completed` arrives, order becomes paid, subscription active, invoice number issued, Admin > Payments shows the row badged **Test**.
- [ ] Replay the same event from the Dashboard: nothing changes (no second grant, no second ledger row).
- [ ] Declined card `4000 0000 0000 0002`: order failed, no entitlement.
- [ ] Session payment and a chat-offer payment: provider ledger earning appears; the provider sees only their own balance.
- [ ] Admin full refund of a test order: Stripe refund id recorded, entitlement/package cancelled, provider clawback booked; a second click does not refund twice.
- [ ] Cancel a subscription: renewal stops, no refund.
- [ ] Provider plan purchase by a provider account; a student cannot see or buy it.
- [ ] Admin report shows Test and Live as separate rows; no live row exists.
- [ ] Reload every Admin page: statuses persist (they come from the server).

## 9. External dependencies and open decisions (recorded, none invented)

| Item | Owner of the dependency |
|---|---|
| Public HTTPS staging URL reachable by Stripe + the Stripe Dashboard webhook endpoint and signing secret | owner / deployment |
| Rolled (new) Stripe test keys entered in Admin | owner |
| Person performing the hosted test-card payment | owner / QA |
| CA bundle file on the staging server | deployment |
| LIVE: owner approval, live keys, live webhook, Stripe business verification (KYC), account country | owner (not requested now) |
| ILS support and Connect eligibility for the Stripe account's country | owner + Stripe |
| Connect payouts: who is paid, when, minimum amount, fees on transfers, tax/reporting, refund-after-payout (negative balance) policy | client decision (CLIENT-DECISIONS-OPEN.md) |
| Israeli tax-invoice format | client / accountant |
| Chat-message counting rule (nothing is counted today) | client |
| Provider plan prices and paid-plan prices/trial/discounts | client (none invented) |
| Run the 2 migrations on the staging MySQL after a backup (already rehearsed on isolated MySQL 8.4) | deployment |

## 10. Connect payouts: prepared and tested, still disabled

Prepared: `ProviderPayoutService`, `POST /api/v1/mentor/payouts/onboarding`, per-environment Connect accounts, `account.updated` sync, ledger-first transfers.
Disabled: `billing.payouts.enabled` = false (Platform Settings > "Pay providers automatically"). While off, every payout action returns 409 / throws and nothing is sent to Stripe. No scheduler job and no admin "pay now" button exist on purpose.

Design verified in this closure (mocked in PHPUnit; concurrency and ambiguity also against real MySQL with HTTP faked, 6 parallel processes):
- **Authorization:** guests 401, non-providers 403 on `/mentor/payouts` and the onboarding route; a provider only ever sees their own ledger; no route exists to trigger a transfer (service only).
- **Environment isolation:** accounts are unique per (provider, environment); a transfer uses only the ACTIVE environment's account (a live account is never used while test is active); a live `account.updated` never changes a test account.
- **Available balance:** only earnings past their hold date, minus payouts that are paid OR pending (a pending payout already reserves the money); a failed payout reserves nothing; money on hold and other providers' money are never paid.
- **Concurrency:** the provider's account row is locked while the payout row is booked; 6 concurrent requests produced ONE payout row for 9500 and every Stripe call carried the same Idempotency-Key and amount; later requests paid 0.
- **Idempotency / retry:** the Stripe call happens after the commit with the row's `entry_key` as Idempotency-Key.
- **Ambiguous failures** (timeout, connection error, HTTP 5xx, 409, 429): the row stays `pending` with its ORIGINAL amount; a retry resends the same key and amount, even after new earnings arrived (those are paid by a separate, second transfer). Verified: timeout, 500, timeout, then success = 4 calls, 1 key, 1 paid row.
- **Definite refusal** (other 4xx): the row becomes `failed`, the balance is released, and the next attempt gets a new key.
- Not verified: any real Stripe Connect call. Needs a Connect-enabled Stripe account and the owner's eligibility/payout policy.

## 11. Suggested commit message

```
feat(payments): Stripe test/live environments, chat-package and provider-plan billing, Connect payout preparation

- Stripe provider (14th integration) with separate encrypted TEST and LIVE credentials, per-environment checks and webhook verification;
  live stays disabled until the owner setting, credentials, passed connection check and signed live webhook exist
- Checkout for subscriptions, sessions, chat packages and provider plans; frozen CheckoutCalculator amounts; idempotent signed webhooks
- Admin refunds, provider earnings ledger, Connect payout preparation (disabled), Test/Live badges and filters in reports
- INTEGRATIONS_CA_BUNDLE for TLS (verification never disabled); migrations 2026_12_11_100000 and 2026_12_11_100100
- Connect payouts: idempotent reserve-then-transfer, retry-safe on ambiguous failures, transfers disabled by default
- Mocked-provider tests only; no live verification
```

Add `Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>` as the last line (the attribution this session requires); drop it if you commit without Claude's help.

## 12. GO / NO-GO

- **GO: deploy to STAGING in TEST mode.** Complete for the approved scope, focused tests green (32/32, 106/106, 38/38), tsc and production build clean, both migrations rehearsed on MySQL 8.4 from the real staging schema, live and payouts are off by default and refuse to run.
  Conditions: allowlist = exactly the 2 migrations of section 4; take a database backup first (the only real rollback); CA bundle configured; test keys rolled and entered; section 8 checklist performed.
- **NO-GO: LIVE payments.** No live credentials, live webhook, KYC, owner approval or real-provider verification.
- **NO-GO: Connect transfers.** Eligibility and the payout policy are undecided; nothing verified with real Stripe Connect.
- **Not "verified":** S-24 (real signed webhook + paid hosted Checkout) stays open until section 8 is done by a person with Dashboard evidence.
- Residual risk: full backend suite and full Playwright were not re-run after the Stripe work (reserved for the final A-to-Z regression); the 13 e2e specs were not re-run in this closure.

