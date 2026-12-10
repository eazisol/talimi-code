<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BillingTest extends TestCase
{
    use RefreshDatabase;

    public function test_quote_is_public_validated_and_uses_client_values(): void
    {
        $r = $this->getJson('/api/v1/billing/quote?price_minor=10000&currency=USD')->assertOk();
        $this->assertSame(1525, $r->json('data.vat_minor')); // recommended default: displayed prices INCLUDE 18 % VAT (10000 x 1800 / 11800)
        config(['billing.vat_mode' => 'exclusive']); // the alternative an administrator may choose in Platform Settings
        $this->assertSame(1800, $this->getJson('/api/v1/billing/quote?price_minor=10000&currency=USD')->json('data.vat_minor'));
        config(['billing.vat_mode' => 'inclusive']);
        $this->assertSame(424, $r->json('data.platform_commission_minor')); // 5 % of the net price (10000 - 1525 VAT = 8475) in the inclusive default
        $this->getJson('/api/v1/billing/quote?price_minor=100&currency=EUR')->assertUnprocessable();
        $this->getJson('/api/v1/billing/quote?price_minor=-1&currency=ILS')->assertUnprocessable();
    }

    public function test_cancel_stops_renewal_without_refund_and_keeps_paid_period(): void
    {
        $u = User::create(['name' => 'S', 'email' => 's@example.com', 'password' => 'password']);
        $plan = Plan::create(['code' => 'student', 'name' => 'Student', 'price_cents' => 1000, 'interval' => 'month', 'features' => []]);
        Subscription::create(['user_id' => $u->id, 'plan_id' => $plan->id, 'status' => 'active', 'started_at' => now(), 'ends_at' => now()->addDays(20)]);

        $r = $this->actingAs($u)->postJson('/api/v1/subscription/cancel')->assertOk();
        $this->assertFalse($r->json('data.renews'));
        $this->assertFalse($r->json('data.refund'));
        $this->assertSame('active', $r->json('data.status'));
        $first = $r->json('data.cancel_requested_at');
        $this->assertSame($first, $this->actingAs($u)->postJson('/api/v1/subscription/cancel')->json('data.cancel_requested_at')); // idempotent
        $this->actingAs($u)->getJson('/api/v1/subscription')->assertOk()->assertJsonPath('data.renews', false);
    }

    public function test_cancel_without_subscription_and_guests_are_refused(): void
    {
        $u = User::create(['name' => 'S', 'email' => 's@example.com', 'password' => 'password']);
        $this->actingAs($u)->postJson('/api/v1/subscription/cancel')->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/subscription/cancel')->assertUnauthorized();
    }
}
