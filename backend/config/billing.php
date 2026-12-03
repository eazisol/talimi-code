<?php

// Client-confirmed 2026-12-03: buyer currency USD or ILS, VAT 18 %, commission default 5 % (config/commission.php),
// the buyer pays the payment-processing fee. NOT confirmed (so provisional and flagged in every snapshot): whether
// prices include VAT, whether VAT applies to the commission / processing fee, the FX source, the gateway fee schedule.
// Calculation only: no gateway, charge or payout is activated by this configuration.
return [
    'currencies' => ['USD', 'ILS'],
    'vat_rate_bps' => (int) env('BILLING_VAT_RATE_BPS', 1800), // basis points: 1800 = 18 %
    'vat_mode' => env('BILLING_VAT_MODE', 'exclusive'), // exclusive | inclusive (provisional, unconfirmed)
    'vat_applies_to_processing_fee' => (bool) env('BILLING_VAT_ON_PROCESSING_FEE', false), // provisional
    'processing_fee_bps' => (int) env('BILLING_PROCESSING_FEE_BPS', 0), // gateway schedule unknown: 0 until a gateway is approved
    'processing_fee_fixed_minor' => (int) env('BILLING_PROCESSING_FEE_FIXED_MINOR', 0),
    // Client confirmed: cancelling stops FUTURE renewal and gives no refund. Access afterwards is NOT confirmed:
    // 'until_period_end' keeps the already-paid period (provisional); 'immediate' ends access now.
    'access_after_cancel' => env('BILLING_ACCESS_AFTER_CANCEL', 'until_period_end'),
];
