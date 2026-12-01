<?php

// Commission model (pending client decision). Defaults reproduce the pre-existing 15 % behaviour, so nothing changes until the
// owner sets COMMISSION_MODEL. Calculation only: no charge, no payout, no payment activation.
return [
    'model' => env('COMMISSION_MODEL', 'percentage'), // percentage | fixed
    'percentage_rate' => (float) env('COMMISSION_PERCENTAGE_RATE', 0.15), // 0.05 = 5 %
    'fixed_fee_cents' => (int) env('COMMISSION_FIXED_FEE_CENTS', 0), // e.g. 500 = 5.00 ILS per transaction
    'currency' => env('COMMISSION_CURRENCY', 'ILS'),
];
