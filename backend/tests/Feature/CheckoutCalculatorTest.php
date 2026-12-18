<?php

namespace Tests\Feature;

use App\Services\CheckoutCalculator;
use App\Services\CommissionCalculator;
use Tests\TestCase;

class CheckoutCalculatorTest extends TestCase
{
    private function calc(string $mode = 'exclusive', int $procBps = 0, int $procFixed = 0, bool $vatOnFee = false): CheckoutCalculator
    {
        return new CheckoutCalculator(1800, $mode, $vatOnFee, $procBps, $procFixed, new CommissionCalculator('percentage', 0.05, 0));
    }

    public function test_exclusive_vat_and_five_percent_commission_in_usd(): void
    {
        $b = $this->calc()->breakdown(10000, 'usd');
        $this->assertSame('USD', $b['currency']);
        $this->assertSame(1800, $b['vat_minor']);
        $this->assertSame(11800, $b['buyer_total_minor']);
        $this->assertSame(500, $b['platform_commission_minor']);
        $this->assertSame(9500, $b['provider_net_minor']);
        $this->assertSame('none', $b['snapshot']['fx_conversion']);
        $this->assertTrue($b['provisional']);
        $this->assertContains('vat_inclusive_or_exclusive', $b['snapshot']['unconfirmed_assumptions']);
    }

    public function test_inclusive_vat_extracts_vat_without_changing_the_total(): void
    {
        $b = $this->calc('inclusive')->breakdown(11800, 'ILS');
        $this->assertSame(1800, $b['vat_minor']);
        $this->assertSame(10000, $b['price_net_minor']);
        $this->assertSame(11800, $b['buyer_total_minor']);
    }

    public function test_buyer_pays_processing_fee_and_parts_sum_to_total(): void
    {
        $b = $this->calc('exclusive', 290, 30, true)->breakdown(999, 'ILS');
        $this->assertSame(
            $b['price_net_minor'] + $b['vat_minor'] + $b['processing_fee_minor'] + $b['processing_fee_vat_minor'],
            $b['buyer_total_minor'],
        );
        $this->assertSame(180, $b['vat_minor']);          // 999 * 18 % = 179.82
        $this->assertSame(59, $b['processing_fee_minor']); // 999 * 2.9 % = 28.97 -> 29 + 30
    }

    public function test_free_price_has_no_fees_and_unsupported_currency_is_refused(): void
    {
        $b = $this->calc('exclusive', 290, 30)->breakdown(0, 'USD');
        $this->assertSame(0, $b['buyer_total_minor']);
        $this->expectException(\InvalidArgumentException::class);
        $this->calc()->breakdown(100, 'EUR');
    }
}
