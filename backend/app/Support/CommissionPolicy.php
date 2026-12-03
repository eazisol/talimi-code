<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Client-confirmed commission policy (2026-12-03): 5 % percentage by default.
 * An earlier admin-saved percentage setting (for example the previous 15 % default that was once saved) must not silently
 * keep overriding it, so applying the policy APPENDS a labeled history row. It never edits or deletes history, and an
 * explicit fixed-fee choice is left alone (the fixed model stays available) but is flagged as differing from the policy.
 */
final class CommissionPolicy
{
    public const RATE = 0.05;

    public const NOTE = 'Client-confirmed policy 2026-12-03: platform commission 5 % (replaces the earlier saved percentage).';

    /** @return bool true when a policy row was appended */
    public static function apply(): bool
    {
        $latest = DB::table('commission_settings')->orderByDesc('id')->first();
        if (! $latest || $latest->model !== 'percentage' || abs((float) $latest->percentage_rate - self::RATE) < 0.00001) {
            return false;
        }
        DB::table('commission_settings')->insert([
            'model' => 'percentage', 'percentage_rate' => self::RATE, 'fixed_fee_cents' => (int) $latest->fixed_fee_cents,
            'currency' => $latest->currency, 'note' => self::NOTE, 'changed_by' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return true;
    }

    public static function differs(array $active): bool
    {
        return ($active['model'] ?? 'percentage') !== 'percentage' || abs((float) ($active['percentage_rate'] ?? 0) - self::RATE) >= 0.00001;
    }
}
