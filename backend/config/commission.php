<?php

// Commission model (pending client decision). Default is the client-confirmed 5 % (2026-12-03); the fixed-fee model stays available but is not the default. Until the
// owner sets COMMISSION_MODEL. Calculation only: no charge, no payout, no payment activation.
return [
    'model' => env('COMMISSION_MODEL', 'percentage'), // percentage | fixed
    'percentage_rate' => (float) env('COMMISSION_PERCENTAGE_RATE', 0.05), // 0.05 = 5 %
    'fixed_fee_cents' => (int) env('COMMISSION_FIXED_FEE_CENTS', 0), // e.g. 500 = 5.00 ILS per transaction
    'currency' => env('COMMISSION_CURRENCY', 'ILS'),
];
