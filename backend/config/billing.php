<?php

// Client-confirmed 2026-12-03: buyer currency USD or ILS, VAT 18 %, commission default 5 % (config/commission.php),
// the buyer pays the payment-processing fee. NOT confirmed (so provisional and flagged in every snapshot): whether
// prices include VAT, whether VAT applies to the commission / processing fee, the FX source, the gateway fee schedule.
// Calculation only: no gateway, charge or payout is activated by this configuration.
return [
    'currencies' => ['USD', 'ILS'],
    'vat_rate_bps' => (int) env('BILLING_VAT_RATE_BPS', 1800), // basis points: 1800 = 18 %
    'vat_mode' => env('BILLING_VAT_MODE', 'inclusive'), // exclusive | inclusive: recommended default inclusive (client authorised 2026-12-10), provisional until accounting verifies
    'vat_applies_to_processing_fee' => (bool) env('BILLING_VAT_ON_PROCESSING_FEE', false), // provisional
    'processing_fee_bps' => (int) env('BILLING_PROCESSING_FEE_BPS', 0), // gateway schedule unknown: 0 until a gateway is approved
    'processing_fee_fixed_minor' => (int) env('BILLING_PROCESSING_FEE_FIXED_MINOR', 0),
    // Client confirmed: cancelling stops FUTURE renewal and gives no refund. Access afterwards is NOT confirmed:
    // 'until_period_end' keeps the already-paid period (provisional); 'immediate' ends access now.
    'access_after_cancel' => env('BILLING_ACCESS_AFTER_CANCEL', 'until_period_end'),

    // --- Administrator-managed (Admin > Platform Settings, 2026-12-10). Defaults are the client-authorised recommendations; unverified ones stay provisional.
    'default_currency' => env('BILLING_DEFAULT_CURRENCY', 'ILS'),
    'commission_base' => 'net_of_vat', // net_of_vat | shown_price: what the platform commission percentage is taken from
    'vat_on_commission' => false, // Talimi's own commission invoice: VAT shown on top (provisional, ask the accountant)
    'rounding' => 'half_up', // half_up | down | up (applied once per component, on integers)
    'fx' => [
        'source' => 'provider_rate_at_payment', // provider_rate_at_payment | bank_of_israel_daily | fixed_admin_rate
        'lock' => 'at_payment', // at_checkout | at_payment | at_payout
        'fixed_rate_ils_per_usd' => 0, // only used when source = fixed_admin_rate; 0 = not set
    ],
    'refunds' => [
        'provider_cancel_full_refund' => true,
        'completed_session' => 'none', // none | manual_review (consumer-rights and dispute rules still apply)
        'window_days' => 7, // how long after payment a buyer may ask (not for provider cancellations)
        'commission_reversal' => 'proportional', // proportional | none | full
        'processing_fee' => 'not_refunded', // refunded | not_refunded
        'chat_package' => 'manual_review', // none | unused_proportional | manual_review
    ],

    // Stripe (2026-12-11), all administrator-managed in Platform Settings. Test mode first: live payments are off.
    'stripe' => [
        'intervals' => ['monthly', 'yearly'],
        'upgrade_proration' => 'create_prorations', // create_prorations | none
        'downgrade_timing' => 'period_end', // period_end | immediate (never refunds)
        'session_payments' => true,
        'chat_packages' => true,
        'provider_plans' => true,
        'session_currency' => 'USD', // currency of provider session prices (stored without one)
        'checkout_expiry_minutes' => 60,
    ],
    'payouts' => [
        'enabled' => false, // provider earnings are a ledger only; real payouts need Stripe Connect and an owner decision
        'hold_days' => 7,
    ],
    'invoice_prefix' => 'TLM',
];
