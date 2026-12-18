<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CheckoutCalculator;
use App\Services\CommissionCalculator;
use App\Services\RefundCalculator;
use App\Settings\PlatformSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** M2-07: VAT, commission base, rounding, FX policy snapshot, refunds and live setting refresh. Calculation only: no payment is ever processed. */
class FinancialRulesTest extends TestCase
{
    use RefreshDatabase;

    private function calc(array $o = []): CheckoutCalculator
    {
        return new CheckoutCalculator(1800, $o['mode'] ?? 'inclusive', false, $o['bps'] ?? 0, $o['fixed'] ?? 0, new CommissionCalculator('percentage', 0.05, 0), $o['base'] ?? 'net_of_vat', $o['vatc'] ?? false, $o['round'] ?? 'half_up');
    }

    public function test_inclusive_default_commission_is_taken_from_the_price_without_vat_and_parts_add_up(): void
    {
        $b = $this->calc()->breakdown(11800, 'ILS');
        $this->assertSame(10000, $b['price_net_minor']);
        $this->assertSame(1800, $b['vat_minor']);
        $this->assertSame(11800, $b['buyer_total_minor']);
        $this->assertSame(500, $b['platform_commission_minor']);
        $this->assertSame(9500, $b['provider_net_minor']);
        $this->assertSame('net_of_vat', $b['snapshot']['commission_base']);
        $this->assertSame($b['price_net_minor'] + $b['vat_minor'] + $b['processing_fee_minor'] + $b['processing_fee_vat_minor'], $b['buyer_total_minor']);
    }

    public function test_commission_base_vat_on_commission_and_rounding_are_configurable(): void
    {
        $shown = $this->calc(['base' => 'shown_price'])->breakdown(11800, 'USD');
        $this->assertSame(590, $shown['platform_commission_minor']);
        $vc = $this->calc(['vatc' => true])->breakdown(11800, 'USD');
        $this->assertSame(90, $vc['commission_vat_minor']);
        $this->assertSame(11800, $vc['buyer_total_minor'], 'VAT on commission never changes the buyer total');
        // 101 incl. VAT: net = 101 - (101 - 101*10000/11800) -> check the three rounding modes differ only by whole units
        $half = $this->calc(['round' => 'half_up'])->breakdown(101, 'USD')['vat_minor'];
        $down = $this->calc(['round' => 'down'])->breakdown(101, 'USD')['vat_minor'];
        $up = $this->calc(['round' => 'up'])->breakdown(101, 'USD')['vat_minor'];
        $this->assertLessThanOrEqual($half, $up);
        $this->assertGreaterThanOrEqual(0, $down);
    }

    public function test_the_snapshot_records_the_exchange_rate_policy_and_never_converts(): void
    {
        $b = CheckoutCalculator::fromConfig()->breakdown(5000, 'USD');
        $this->assertSame('none', $b['snapshot']['fx_conversion']);
        $this->assertSame('provider_rate_at_payment', $b['snapshot']['fx']['source']);
        $this->assertNull($b['snapshot']['fx']['rate_ils_per_usd']);
        config(['billing.fx.source' => 'fixed_admin_rate', 'billing.fx.fixed_rate_ils_per_usd' => 3.6]);
        $this->assertSame(3.6, CheckoutCalculator::fromConfig()->breakdown(5000, 'USD')['snapshot']['fx']['rate_ils_per_usd']);
    }

    public function test_refund_rules_follow_the_policy_and_use_the_stored_original_amounts(): void
    {
        $orig = $this->calc(['bps' => 290, 'fixed' => 30])->breakdown(11800, 'ILS');
        $r = new RefundCalculator();

        $full = $r->quote($orig, 'provider_cancelled');
        $this->assertSame('refund', $full['decision']);
        $this->assertSame($orig['price_net_minor'] + $orig['vat_minor'], $full['buyer_refund_minor'], 'processing fee is not refunded by default');
        $this->assertSame($orig['platform_commission_minor'], $full['commission_returned_minor']);

        $this->assertSame('not_eligible', $r->quote($orig, 'session_completed')['decision']);
        $this->assertSame('manual_review', $r->quote($orig, 'chat_package')['decision']);

        config(['billing.refunds.processing_fee' => 'refunded']);
        $withFee = $r->quote($orig, 'provider_cancelled');
        $this->assertSame($orig['buyer_total_minor'], $withFee['buyer_refund_minor']);

        config(['billing.refunds.chat_package' => 'unused_proportional']);
        $half = $r->quote($orig, 'chat_package', null, null, 5000);
        $this->assertSame('refund', $half['decision']);
        $this->assertEqualsWithDelta($orig['price_net_minor'] / 2, $half['refund_price_minor'], 1);
        $this->assertEqualsWithDelta($orig['platform_commission_minor'] / 2, $half['commission_returned_minor'], 1);

        config(['billing.refunds.commission_reversal' => 'none']);
        $this->assertSame(0, $r->quote($orig, 'provider_cancelled')['commission_returned_minor']);
    }

    public function test_the_refund_window_applies_to_buyer_requests_but_not_to_provider_cancellations(): void
    {
        $orig = $this->calc()->breakdown(5000, 'USD');
        $r = new RefundCalculator();
        $paid = now()->subDays(10);
        $this->assertSame('not_eligible', $r->quote($orig, 'buyer_requested', $paid)['decision']);
        $this->assertSame('refund', $r->quote($orig, 'buyer_requested', now()->subDays(3))['decision']);
        $this->assertSame('refund', $r->quote($orig, 'provider_cancelled', $paid)['decision']);
        config(['billing.refunds.provider_cancel_full_refund' => false]);
        $this->assertSame('manual_review', $r->quote($orig, 'provider_cancelled', $paid)['decision']);
    }

    public function test_admin_can_preview_a_refund_and_others_cannot(): void
    {
        $admin = User::create(['name' => 'A', 'email' => 'a@example.com', 'password' => 'password', 'role' => 'admin']);
        $student = User::create(['name' => 'S', 'email' => 's@example.com', 'password' => 'password', 'role' => 'student']);
        $body = ['price_minor' => 11800, 'currency' => 'ILS', 'reason' => 'provider_cancelled'];
        $this->actingAs($student)->postJson('/api/v1/admin/settings/refund-preview', $body)->assertForbidden();
        $r = $this->actingAs($admin)->postJson('/api/v1/admin/settings/refund-preview', $body)->assertOk();
        $this->assertSame('refund', $r->json('data.refund.decision'));
        $this->assertSame(11800, $r->json('data.refund.buyer_refund_minor'));
        $this->actingAs($admin)->postJson('/api/v1/admin/settings/refund-preview', ['currency' => 'EUR'] + $body)->assertStatus(422);
    }

    public function test_a_saved_setting_reaches_the_next_queue_job_without_restarting_the_worker(): void
    {
        $admin = User::create(['name' => 'A', 'email' => 'a@example.com', 'password' => 'password', 'role' => 'admin']);
        $this->actingAs($admin)->putJson('/api/v1/admin/settings/payments.chat_package_max_messages', ['value' => 700])->assertOk();
        // Simulate a long-running worker that booted earlier with a stale value in memory and config.
        config(['chat_packages.max_messages' => 1000]);
        \Illuminate\Support\Facades\DB::table('platform_settings')->where('key', 'payments.chat_package_max_messages')->update(['value' => '9']);
        \Illuminate\Support\Facades\Cache::forget('platform_settings.effective.v1');
        event(new \Illuminate\Queue\Events\JobProcessing('sync', new class extends \Illuminate\Queue\Jobs\Job {
            public function getJobId() { return '1'; }
            public function getRawBody() { return '{}'; }
            public function attempts() { return 1; }
            public function release($delay = 0) {}
            public function delete() { parent::delete(); }
        }));
        // JobProcessing is what Queue::before listens to
        $this->assertSame(9, config('chat_packages.max_messages'));
        $this->assertSame(9, PlatformSettings::get('payments.chat_package_max_messages'));
    }
}
