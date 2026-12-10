<?php

namespace App\Services;

use InvalidArgumentException;

/**
 * Buyer-facing price breakdown in integer minor units (cents/agorot) for USD or ILS. Pure calculation: it charges nothing.
 *
 *   price (provider's price)  -> VAT (18 %) -> processing fee (paid by the BUYER) -> total
 *   platform commission (default 5 %) is taken from the provider's price (see CommissionCalculator) and never added to the buyer's total.
 *
 * Rounding: half away from zero, once per component, on integers (basis points), so totals always equal the sum of the parts.
 * No FX conversion is performed: an amount stays in the currency it was priced in. The snapshot lists the unconfirmed
 * assumptions so a later decision can be applied without rewriting stored history.
 */
final class CheckoutCalculator
{
    public function __construct(
        private readonly int $vatBps,
        private readonly string $vatMode,
        private readonly bool $vatOnProcessingFee,
        private readonly int $processingBps,
        private readonly int $processingFixedMinor,
        private readonly CommissionCalculator $commission,
        private readonly string $commissionBase = 'net_of_vat',
        private readonly bool $vatOnCommission = false,
        private readonly string $rounding = 'half_up',
        private readonly array $fx = ['source' => 'provider_rate_at_payment', 'lock' => 'at_payment', 'fixed_rate_ils_per_usd' => 0],
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            max(0, (int) config('billing.vat_rate_bps', 1800)),
            config('billing.vat_mode') === 'inclusive' ? 'inclusive' : 'exclusive',
            (bool) config('billing.vat_applies_to_processing_fee', false),
            max(0, (int) config('billing.processing_fee_bps', 0)),
            max(0, (int) config('billing.processing_fee_fixed_minor', 0)),
            CommissionCalculator::fromConfig(),
            config('billing.commission_base') === 'shown_price' ? 'shown_price' : 'net_of_vat',
            (bool) config('billing.vat_on_commission', false),
            in_array(config('billing.rounding'), ['half_up', 'down', 'up'], true) ? (string) config('billing.rounding') : 'half_up',
            (array) config('billing.fx', []) + ['source' => 'provider_rate_at_payment', 'lock' => 'at_payment', 'fixed_rate_ils_per_usd' => 0],
        );
    }

    /** @return array<string, mixed> */
    public function breakdown(int $priceMinor, string $currency): array
    {
        $currency = strtoupper($currency);
        if (! in_array($currency, (array) config('billing.currencies', ['USD', 'ILS']), true)) {
            throw new InvalidArgumentException('Unsupported currency: '.$currency);
        }
        $priceMinor = max(0, $priceMinor);

        if ($this->vatMode === 'inclusive') {
            $vat = $priceMinor - $this->div($priceMinor * 10000, 10000 + $this->vatBps);
            $net = $priceMinor - $vat;
        } else {
            $net = $priceMinor;
            $vat = $this->div($net * $this->vatBps, 10000);
        }

        $processing = $priceMinor > 0 ? $this->div($priceMinor * $this->processingBps, 10000) + $this->processingFixedMinor : 0;
        $processingVat = $this->vatOnProcessingFee ? $this->div($processing * $this->vatBps, 10000) : 0;
        $total = $net + $vat + $processing + $processingVat;

        // Commission base is an administrator choice (provisional): the price without VAT (default) or the full shown price.
        $commissionBase = $this->commissionBase === 'shown_price' ? $priceMinor : $net;
        $commission = $this->commission->feeCents($commissionBase);
        $commissionVat = $this->vatOnCommission ? $this->div($commission * $this->vatBps, 10000) : 0;

        return [
            'currency' => $currency,
            // Always true until the client confirms the VAT base, FX source and fee schedule (see snapshot.unconfirmed_assumptions).
            'provisional' => true,
            'price_net_minor' => $net,
            'vat_minor' => $vat,
            'processing_fee_minor' => $processing,
            'processing_fee_vat_minor' => $processingVat,
            'buyer_total_minor' => $total,
            'platform_commission_minor' => $commission,
            'provider_net_minor' => $net - min($net, $commission),
            'commission_vat_minor' => $commissionVat, // shown on the provider statement only; never added to the buyer's total
            'snapshot' => [
                'vat_rate_bps' => $this->vatBps,
                'vat_mode' => $this->vatMode,
                'commission' => $this->commission->describe(),
                'processing_fee_bps' => $this->processingBps,
                'processing_fee_fixed_minor' => $this->processingFixedMinor,
                'commission_base' => $this->commissionBase,
                'commission_base_minor' => $commissionBase,
                'vat_on_commission' => $this->vatOnCommission,
                'vat_on_processing_fee' => $this->vatOnProcessingFee,
                'rounding' => $this->rounding,
                'fx_conversion' => 'none', // no conversion is performed; the policy below is recorded for the day a provider supplies a rate
                'fx' => ['source' => $this->fx['source'], 'lock' => $this->fx['lock'], 'rate_ils_per_usd' => $this->fx['source'] === 'fixed_admin_rate' && (float) $this->fx['fixed_rate_ils_per_usd'] > 0 ? (float) $this->fx['fixed_rate_ils_per_usd'] : null],
                'calculated_at' => now()->toIso8601String(),
                'unconfirmed_assumptions' => ['vat_inclusive_or_exclusive', 'vat_on_commission', 'vat_on_processing_fee', 'processing_fee_schedule', 'fx_source'],
            ],
        ];
    }

    private function div(int $numerator, int $denominator): int
    {
        return match ($this->rounding) {
            'down' => intdiv($numerator, $denominator),
            'up' => intdiv($numerator + $denominator - 1, $denominator),
            default => intdiv(2 * $numerator + $denominator, 2 * $denominator), // round half up, non-negative integers only
        };
    }
}
