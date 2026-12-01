<?php

namespace Tests\Unit;

use App\Services\CommissionCalculator;
use PHPUnit\Framework\TestCase;

class CommissionCalculatorTest extends TestCase
{
    public function test_percentage_model_rounds_per_transaction(): void
    {
        $c = new CommissionCalculator('percentage', 0.05, 0);
        $this->assertSame(500, $c->feeCents(10000));
        $this->assertSame(9500, $c->netCents(10000));
        $this->assertSame(3, $c->feeCents(55)); // 2.75 -> 3
    }

    public function test_fixed_model_charges_a_flat_fee_capped_at_the_price(): void
    {
        $c = new CommissionCalculator('fixed', 0.0, 500);
        $this->assertSame(500, $c->feeCents(10000));
        $this->assertSame(9500, $c->netCents(10000));
        $this->assertSame(300, $c->feeCents(300)); // never more than the price
        $this->assertSame(0, $c->netCents(300));
    }

    public function test_free_or_negative_amounts_carry_no_fee(): void
    {
        foreach ([new CommissionCalculator('fixed', 0.0, 500), new CommissionCalculator('percentage', 0.15, 0)] as $c) {
            $this->assertSame(0, $c->feeCents(0));
            $this->assertSame(0, $c->feeCents(-100));
            $this->assertSame(0, $c->netCents(-100));
        }
    }

    public function test_default_config_reproduces_the_previous_fifteen_percent(): void
    {
        $this->assertSame(150, (new CommissionCalculator('percentage', 0.15, 0))->feeCents(1000));
    }
}
