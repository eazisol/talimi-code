<?php

namespace App\Services;

use App\Models\CommissionSetting;
use Illuminate\Support\Facades\Schema;

/**
 * Platform commission on a provider's session price, in integer cents.
 *
 * Two models, selected by configuration (`config/commission.php`):
 *   - percentage: fee = round(gross * rate)
 *   - fixed:      fee = fixed_fee_cents per transaction
 * The fee never exceeds the gross amount (a free session carries no fee), and is calculated per transaction so totals equal
 * the sum of the rows. This class only CALCULATES. It charges nothing and moves no money: payments stay disabled until approved.
 * The final rates are a pending business decision; the default keeps the behaviour that existed before (15 % percentage).
 */
class CommissionCalculator
{
    public const MODELS = ['percentage', 'fixed'];

    public function __construct(
        private readonly string $model,
        private readonly float $rate,
        private readonly int $fixedFeeCents,
    ) {}

    public static function fromConfig(): self
    {
        // The newest admin-saved setting wins; with none, the config defaults (the pre-existing 15 % behaviour) apply.
        if (Schema::hasTable('commission_settings') && ($s = CommissionSetting::active())) {
            return new self($s->model, max(0.0, min(1.0, $s->percentage_rate)), max(0, $s->fixed_fee_cents));
        }
        $model = (string) config('commission.model', 'percentage');
        if (! in_array($model, self::MODELS, true)) {
            $model = 'percentage';
        }

        return new self(
            $model,
            max(0.0, min(1.0, (float) config('commission.percentage_rate', 0.15))),
            max(0, (int) config('commission.fixed_fee_cents', 0)),
        );
    }

    public function model(): string
    {
        return $this->model;
    }

    public function feeCents(int $grossCents): int
    {
        if ($grossCents <= 0) {
            return 0;
        }
        $fee = $this->model === 'fixed' ? $this->fixedFeeCents : (int) round($grossCents * $this->rate);

        return min($grossCents, max(0, $fee));
    }

    public function netCents(int $grossCents): int
    {
        return max(0, $grossCents) - $this->feeCents($grossCents);
    }

    /** Descriptor for the API / admin screens. */
    public function describe(): array
    {
        return [
            'model' => $this->model,
            'percentage_rate' => $this->rate,
            'fixed_fee_cents' => $this->fixedFeeCents,
            'currency' => config('commission.currency', 'ILS'),
        ];
    }
}
