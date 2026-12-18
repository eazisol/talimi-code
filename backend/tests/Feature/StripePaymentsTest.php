<?php

namespace Tests\Feature;

use App\Integrations\Security\EndpointGuard;
use App\Models\MentorProfile;
use App\Models\MentorSession;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\Plan;
use App\Models\ProviderLedgerEntry;
use App\Models\StripeEvent;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Stripe\StripeApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Stripe end to end with a MOCKED Stripe (Http::fake): checkout, signed webhooks, idempotency, refunds, plan changes, ledger, authorization. Never live verification. */
class StripePaymentsTest extends TestCase
{
    use RefreshDatabase;

    private const WHSEC = 'whsec_testsecret0000';
    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        EndpointGuard::$resolver = fn (string $host) => ['93.184.216.34'];
        config([
            'services.stripe.enabled' => true, 'services.stripe.mode' => 'test', 'services.stripe.test.secret_key' => 'sk_test_abcdefgh12345678', 'services.stripe.test.webhook_secret' => self::WHSEC,
            'services.stripe.live_allowed' => false, 'services.payments.fake' => false, 'app.frontend_url' => 'https://app.example.test',
            'billing.vat_mode' => 'exclusive', 'billing.vat_rate_bps' => 1800, 'billing.processing_fee_bps' => 0, 'billing.processing_fee_fixed_minor' => 0,
            'billing.currencies' => ['USD', 'ILS'], 'billing.default_currency' => 'ILS', 'billing.stripe.session_currency' => 'ILS',
        ]);
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    }

    protected function tearDown(): void
    {
        EndpointGuard::$resolver = null;
        parent::tearDown();
    }

    private function user(string $role = 'student'): User
    {
        $this->n++;
        $u = User::create(['name' => ucfirst($role).$this->n, 'email' => "{$role}{$this->n}@example.com", 'password' => 'password', 'role' => $role]);
        $u->forceFill(['locale' => 'en', 'provider_plan_active' => $role === 'mentor', 'provider_plan_activated_at' => $role === 'mentor' ? now() : null])->save();

        return $u->fresh();
    }

    private function plan(string $code = 'student', int $usd = 1000, int $ils = 3500): Plan
    {
        return Plan::create(['code' => $code, 'name' => ucfirst($code), 'price_cents' => $usd, 'interval' => 'monthly', 'status' => 'active', 'features' => [],
            'prices' => ['USD' => ['month' => $usd, 'year' => $usd * 10], 'ILS' => ['month' => $ils, 'year' => $ils * 10]], 'annual_discount_percent' => 0]);
    }

    private function fakeStripe(array $extra = []): void
    {
        Http::fake($extra + [
            'api.stripe.com/v1/customers' => Http::response(['id' => 'cus_1']),
            'api.stripe.com/v1/checkout/sessions' => Http::response(['id' => 'cs_test_1', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_1']),
            'api.stripe.com/v1/subscriptions/sub_1' => Http::response(['id' => 'sub_1', 'current_period_end' => now()->addMonth()->timestamp, 'items' => ['data' => [['id' => 'si_1']]]]),
            'api.stripe.com/v1/products' => Http::response(['id' => 'prod_2']),
            'api.stripe.com/v1/refunds' => Http::response(['id' => 're_1', 'status' => 'succeeded']),
            'api.stripe.com/v1/checkout/sessions/*' => Http::response(['id' => 'cs_test_1', 'status' => 'open']),
        ]);
    }

    private function checkout(User $u, Plan $p, array $extra = [])
    {
        Sanctum::actingAs($u);

        return $this->postJson('/api/v1/checkout', ['plan_id' => $p->id] + $extra);
    }

    private function webhook(string $type, array $object, ?string $id = null, ?string $secret = self::WHSEC, ?int $ts = null, bool $live = false)
    {
        $raw = json_encode(['id' => $id ?? 'evt_'.bin2hex(random_bytes(6)), 'type' => $type, 'livemode' => $live, 'data' => ['object' => $object]]);
        $header = $secret === null ? '' : StripeApi::signatureHeader($raw, $secret, $ts);

        return $this->call('POST', '/api/v1/webhooks/stripe', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => $header], $raw);
    }

    private function completed(Order $o, array $over = []): array
    {
        return $over + ['id' => 'cs_test_1', 'object' => 'checkout.session', 'payment_status' => 'paid', 'amount_total' => $o->buyer_total_minor, 'currency' => strtolower($o->currency),
            'metadata' => ['order_id' => (string) $o->id], 'payment_intent' => 'pi_1', 'subscription' => $o->kind === 'subscription' ? 'sub_1' : null];
    }

    // ---- availability and security

    public function test_checkout_is_unavailable_until_stripe_is_configured_and_live_keys_are_refused(): void
    {
        $u = $this->user();
        $p = $this->plan();
        config(['services.stripe.enabled' => false]);
        $this->checkout($u, $p)->assertStatus(503)->assertJsonPath('code', 'PAYMENTS_UNAVAILABLE');
        // LIVE selected, live credentials saved, but nothing approved or verified: never usable, never falls back to test
        config(['services.stripe.enabled' => true, 'services.stripe.mode' => 'live', 'services.stripe.live.secret_key' => 'sk_live_abcdefgh12345678', 'services.stripe.live.webhook_secret' => 'whsec_livesecret0000']);
        $this->checkout($u, $p)->assertStatus(503);
        $this->assertSame(0, Order::count());
        config(['services.stripe.live_allowed' => true]); // only the owner can flip this in Platform Settings
        $this->checkout($u, $p)->assertStatus(503); // still no passed live connection check and no verified live webhook
        \App\Services\Stripe\StripeEnvironment::recordVerification('live', 'connection', 'sk_live_abcdefgh12345678');
        $this->checkout($u, $p)->assertStatus(503); // webhook still unverified
        \App\Services\Stripe\StripeEnvironment::recordVerification('live', 'webhook', 'whsec_livesecret0000');
        $this->fakeStripe();
        $this->checkout($u, $p)->assertOk();
        $this->assertSame('live', Order::latest('id')->first()->mode);
    }

    public function test_the_signature_check_accepts_a_good_header_and_rejects_wrong_secret_changed_body_and_old_timestamps(): void
    {
        $body = '{"a":1}';
        $this->assertTrue(StripeApi::verifySignature($body, StripeApi::signatureHeader($body, 'k'), 'k'));
        $this->assertFalse(StripeApi::verifySignature($body, StripeApi::signatureHeader($body, 'x'), 'k'));
        $this->assertFalse(StripeApi::verifySignature($body.' ', StripeApi::signatureHeader($body, 'k'), 'k'));
        $this->assertFalse(StripeApi::verifySignature($body, StripeApi::signatureHeader($body, 'k', time() - 4000), 'k'));
        $this->assertFalse(StripeApi::verifySignature($body, '', 'k'));
        $this->assertFalse(StripeApi::verifySignature($body, 't=abc,v1=zz', 'k'));
    }

    // ---- checkout

    public function test_a_yearly_ils_subscription_checkout_freezes_the_calculated_total_and_sends_exactly_that_to_stripe(): void
    {
        $this->fakeStripe();
        $u = $this->user();
        $res = $this->checkout($u, $this->plan(), ['interval' => 'yearly', 'currency' => 'ILS'])->assertOk()->assertJsonPath('checkout_url', 'https://checkout.stripe.com/c/pay/cs_test_1');
        $order = Order::findOrFail($res->json('order_id'));
        $this->assertSame('pending', $order->status);
        $this->assertSame('ILS', $order->currency);
        $this->assertSame('yearly', $order->billing_interval);
        $this->assertSame(35000 * 10 / 10 + 6300, $order->buyer_total_minor, '350.00 + 18 % VAT');
        $this->assertSame(6300, $order->vat_minor);
        $this->assertNotEmpty($order->pricing_snapshot['snapshot']['vat_rate_bps']);
        Http::assertSent(function ($r) use ($order) {
            if (! str_ends_with($r->url(), '/v1/checkout/sessions')) {
                return false;
            }
            $d = $r->data();

            return $d['mode'] === 'subscription' && $d['line_items'][0]['price_data']['unit_amount'] == $order->buyer_total_minor
                && $d['line_items'][0]['price_data']['currency'] === 'ils' && $d['line_items'][0]['price_data']['recurring']['interval'] === 'year'
                && $d['metadata']['order_id'] == $order->id && str_contains($d['success_url'], 'app.example.test') && $r->hasHeader('Idempotency-Key');
        });
    }

    public function test_the_browser_can_never_set_a_price_and_unavailable_choices_are_refused(): void
    {
        $this->fakeStripe();
        $u = $this->user();
        $p = $this->plan();
        $this->checkout($u, $p, ['amount' => 1, 'price_minor' => 1])->assertOk();
        $this->assertSame(3500 + 630, Order::first()->buyer_total_minor);
        config(['billing.stripe.intervals' => ['monthly']]);
        $this->checkout($u, $p, ['interval' => 'yearly'])->assertStatus(422);
        $this->checkout($u, $p, ['currency' => 'EUR'])->assertStatus(422);
        $free = Plan::create(['code' => 'freebie', 'name' => 'Free', 'price_cents' => 0, 'interval' => 'monthly', 'status' => 'active', 'features' => []]);
        $this->checkout($u, $free)->assertStatus(422)->assertJsonPath('code', 'PRICE_NOT_SET');
    }

    // ---- webhook processing

    public function test_a_signed_completed_event_grants_the_subscription_once_and_a_replay_changes_nothing(): void
    {
        $this->fakeStripe();
        $u = $this->user();
        $order = Order::findOrFail($this->checkout($u, $this->plan())->json('order_id'));
        $event = 'evt_fixed_1';
        $this->webhook('checkout.session.completed', $this->completed($order), $event)->assertOk();
        $order->refresh();
        $this->assertSame('paid', $order->status);
        $this->assertStringStartsWith('TLM-', $order->invoice_number);
        $sub = Subscription::where('user_id', $u->id)->firstOrFail();
        $this->assertSame('active', $sub->status);
        $this->assertSame('sub_1', $sub->stripe_subscription_id);
        $this->assertTrue($sub->ends_at->isFuture());
        $this->webhook('checkout.session.completed', $this->completed($order), $event)->assertOk()->assertJsonPath('duplicate', true);
        $this->webhook('checkout.session.completed', $this->completed($order), 'evt_other_id')->assertOk(); // same payment, new event id: still no second grant
        $this->assertSame(1, Subscription::where('user_id', $u->id)->count());
        $this->assertSame(2, StripeEvent::count());
    }

    public function test_unsigned_wrong_secret_stale_and_disabled_webhooks_are_rejected_without_side_effects(): void
    {
        $this->fakeStripe();
        $order = Order::findOrFail($this->checkout($this->user(), $this->plan())->json('order_id'));
        $this->webhook('checkout.session.completed', $this->completed($order), null, null)->assertStatus(401);
        $this->webhook('checkout.session.completed', $this->completed($order), null, 'whsec_wrong00000000')->assertStatus(401);
        $this->webhook('checkout.session.completed', $this->completed($order), null, self::WHSEC, time() - 3600)->assertStatus(401);
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(0, StripeEvent::count());
        config(['services.stripe.enabled' => false]);
        $this->webhook('checkout.session.completed', $this->completed($order))->assertStatus(503);
    }

    public function test_a_paid_amount_that_differs_from_the_order_grants_nothing(): void
    {
        $this->fakeStripe();
        $u = $this->user();
        $order = Order::findOrFail($this->checkout($u, $this->plan())->json('order_id'));
        $this->webhook('checkout.session.completed', $this->completed($order, ['amount_total' => 1]))->assertOk();
        $this->assertSame('failed', $order->fresh()->status);
        $this->assertSame('amount_mismatch', $order->fresh()->failure_code);
        $this->assertSame(0, Subscription::count());
    }

    public function test_live_events_are_ignored_while_live_payments_are_disabled(): void
    {
        $this->fakeStripe();
        $order = Order::findOrFail($this->checkout($this->user(), $this->plan())->json('order_id'));
        // a live event is checked with the LIVE signing secret (never the test one) and ignored while live payments are off
        $this->webhook('checkout.session.completed', $this->completed($order), null, self::WHSEC, null, true)->assertStatus(503); // no live secret saved
        config(['services.stripe.live.webhook_secret' => 'whsec_livesecret0000']);
        $this->webhook('checkout.session.completed', $this->completed($order), null, self::WHSEC, null, true)->assertStatus(401); // signed with the test secret
        $this->webhook('checkout.session.completed', $this->completed($order), null, 'whsec_livesecret0000', null, true)->assertOk()->assertJsonPath('ignored', 'live_disabled');
        $this->assertSame('pending', $order->fresh()->status);
        // the verified live signature is remembered for the live environment only
        $this->assertTrue(\App\Services\Stripe\StripeEnvironment::verified('live', 'webhook'));
        $this->assertFalse(\App\Services\Stripe\StripeEnvironment::verified('test', 'webhook'));
    }

    public function test_an_event_only_touches_objects_of_its_own_environment_and_customers_never_cross(): void
    {
        $this->fakeStripe();
        config(['services.stripe.live_allowed' => true, 'services.stripe.live.secret_key' => 'sk_live_abcdefgh12345678', 'services.stripe.live.webhook_secret' => 'whsec_livesecret0000']);
        $u = $this->user();
        $order = Order::findOrFail($this->checkout($u, $this->plan())->json('order_id')); // TEST order
        $this->assertSame('test', $order->mode);
        // a LIVE event carrying the id of a TEST order must grant nothing
        $this->webhook('checkout.session.completed', $this->completed($order), null, 'whsec_livesecret0000', null, true)->assertOk();
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(0, Subscription::count());
        $this->webhook('checkout.session.completed', $this->completed($order))->assertOk();
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertSame('test', Subscription::first()->stripe_mode);
        // the customer id is stored per environment
        $this->assertNotNull($u->fresh()->stripe_customer_id);
        $this->assertNull($u->fresh()->stripe_customer_id_live);
    }

    public function test_a_test_order_is_refunded_with_the_test_key_even_while_live_is_selected(): void
    {
        $this->fakeStripe(['api.stripe.com/v1/refunds' => Http::sequence()->push(['id' => 're_t', 'status' => 'succeeded'])]);
        $u = $this->user();
        $order = Order::findOrFail($this->checkout($u, $this->plan())->json('order_id'));
        $this->webhook('checkout.session.completed', $this->completed($order))->assertOk();
        config(['services.stripe.mode' => 'live']); // new payments would be live (and are blocked), the old test payment is still refundable
        Sanctum::actingAs($this->user('admin'));
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/refund', ['amount_minor' => 1000, 'reason' => 'buyer_requested', 'confirm' => true])->assertOk();
        Http::assertSent(fn ($r) => str_contains($r->url(), '/v1/refunds') && $r->hasHeader('Authorization', 'Bearer sk_test_abcdefgh12345678'));
        $this->assertSame(0, \App\Models\Order::where('mode', 'live')->count());
    }

    public function test_failure_expiry_and_retry_use_the_same_frozen_amounts(): void
    {
        $this->fakeStripe(['api.stripe.com/v1/checkout/sessions' => Http::sequence()
            ->push(['id' => 'cs_test_1', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_1'])->push(['id' => 'cs_test_2', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_2'])]);
        $u = $this->user();
        $order = Order::findOrFail($this->checkout($u, $this->plan(), ['currency' => 'USD'])->json('order_id'));
        $this->webhook('payment_intent.payment_failed', ['id' => 'pi_1', 'metadata' => ['order_id' => (string) $order->id], 'last_payment_error' => ['code' => 'card_declined', 'decline_code' => 'insufficient_funds', 'message' => 'Your card has insufficient funds.']]);
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame('insufficient_funds', $order->fresh()->failure_code);
        $this->webhook('checkout.session.expired', ['id' => 'cs_test_1', 'metadata' => ['order_id' => (string) $order->id]]);
        $this->assertSame('failed', $order->fresh()->status);
        Sanctum::actingAs($u);
        $retry = $this->postJson('/api/v1/checkout/'.$order->id.'/retry')->assertOk();
        $new = Order::findOrFail($retry->json('order_id'));
        $this->assertNotSame($order->id, $new->id);
        $this->assertSame($order->buyer_total_minor, $new->buyer_total_minor);
        $this->assertSame((string) $order->id, $new->retry_of);
        $this->postJson('/api/v1/checkout/'.$new->id.'/retry')->assertStatus(409); // pending orders are not retryable
    }

    public function test_the_buyer_can_cancel_a_pending_payment_and_a_late_webhook_still_settles_it(): void
    {
        $this->fakeStripe();
        $u = $this->user();
        $order = Order::findOrFail($this->checkout($u, $this->plan())->json('order_id'));
        $this->postJson('/api/v1/checkout/'.$order->id.'/cancel')->assertOk()->assertJsonPath('data.status', 'canceled');
        $this->webhook('checkout.session.completed', $this->completed($order))->assertOk(); // money arrived anyway
        $this->assertSame('paid', $order->fresh()->status);
    }

    public function test_renewal_extends_access_a_failed_renewal_marks_past_due_and_recovery_clears_it(): void
    {
        $this->fakeStripe();
        $u = $this->user();
        $order = Order::findOrFail($this->checkout($u, $this->plan())->json('order_id'));
        $this->webhook('checkout.session.completed', $this->completed($order));
        $end = now()->addMonths(2)->timestamp;
        $this->webhook('invoice.payment_failed', ['id' => 'in_2', 'subscription' => 'sub_1']);
        $this->assertSame('past_due', Subscription::first()->payment_state);
        $this->webhook('invoice.paid', ['id' => 'in_2', 'subscription' => 'sub_1', 'billing_reason' => 'subscription_cycle', 'amount_paid' => 1180, 'currency' => 'usd', 'lines' => ['data' => [['period' => ['end' => $end]]]], 'hosted_invoice_url' => 'https://invoice.stripe.com/i/x']);
        $sub = Subscription::first();
        $this->assertSame('ok', $sub->payment_state);
        $this->assertEquals($end, $sub->ends_at->timestamp);
        $this->assertSame(2, Order::where('user_id', $u->id)->where('status', 'paid')->count());
        $this->webhook('invoice.paid', ['id' => 'in_2', 'subscription' => 'sub_1', 'billing_reason' => 'subscription_cycle', 'amount_paid' => 1180, 'currency' => 'usd', 'lines' => ['data' => [['period' => ['end' => $end]]]]], 'evt_again');
        $this->assertSame(2, Order::where('user_id', $u->id)->where('status', 'paid')->count(), 'the same invoice never creates a second order');
    }

    // ---- plan changes and cancellation

    public function test_a_downgrade_is_scheduled_for_the_next_renewal_without_a_refund_and_an_upgrade_follows_the_proration_setting(): void
    {
        $this->fakeStripe();
        $u = $this->user();
        $basic = $this->plan('basic', 500, 1800);
        $pro = $this->plan('pro', 2000, 7000);
        $order = Order::findOrFail($this->checkout($u, $pro, ['currency' => 'USD'])->json('order_id'));
        $this->webhook('checkout.session.completed', $this->completed($order));
        Sanctum::actingAs($u);
        $this->postJson('/api/v1/subscription/change', ['plan_id' => $basic->id])->assertOk()->assertJsonPath('data.change', 'downgrade')->assertJsonPath('data.effective', 'next_renewal')->assertJsonPath('data.refund', false);
        $sub = Subscription::first();
        $this->assertSame($pro->id, $sub->plan_id, 'access follows the paid plan until the period ends');
        $this->assertSame($basic->id, $sub->pending_plan_id);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/v1/subscriptions/sub_1') && ($r->data()['proration_behavior'] ?? null) === 'none');
        $this->webhook('invoice.paid', ['id' => 'in_9', 'subscription' => 'sub_1', 'billing_reason' => 'subscription_cycle', 'amount_paid' => 590, 'currency' => 'usd', 'lines' => ['data' => [['period' => ['end' => now()->addMonths(2)->timestamp]]]]]);
        $this->assertSame($basic->id, $sub->fresh()->plan_id);
        $this->assertNull($sub->fresh()->pending_plan_id);
        // upgrade with proration on: immediate
        $this->postJson('/api/v1/subscription/change', ['plan_id' => $pro->id])->assertOk()->assertJsonPath('data.change', 'upgrade')->assertJsonPath('data.effective', 'now');
        $this->assertSame($pro->id, $sub->fresh()->plan_id);
        $this->postJson('/api/v1/subscription/change', ['plan_id' => $pro->id])->assertStatus(409);
    }

    public function test_cancelling_stops_renewal_at_stripe_and_never_refunds(): void
    {
        $this->fakeStripe();
        $u = $this->user();
        $order = Order::findOrFail($this->checkout($u, $this->plan())->json('order_id'));
        $this->webhook('checkout.session.completed', $this->completed($order));
        Sanctum::actingAs($u);
        $this->postJson('/api/v1/subscription/cancel')->assertOk()->assertJsonPath('data.renews', false)->assertJsonPath('data.refund', false);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/v1/subscriptions/sub_1') && ($r->data()['cancel_at_period_end'] ?? null) === 'true');
        $this->assertSame('active', Subscription::first()->status);
    }

    // ---- provider sessions, ledger, refunds

    /** @return array{0: MentorSession, 1: User, 2: User} */
    private function booked(int $price = 10000): array
    {
        $mentor = $this->user('mentor');
        $profile = MentorProfile::create(['user_id' => $mentor->id, 'slug' => 'm-'.$mentor->id, 'profession' => 'Tutor', 'verification_status' => 'approved', 'is_listed' => true, 'timezone' => 'UTC']);
        $student = $this->user();
        $s = MentorSession::create(['mentor_profile_id' => $profile->id, 'mentor_id' => $mentor->id, 'student_id' => $student->id, 'type' => 'zoom', 'status' => 'upcoming', 'scheduled_at' => now()->addDays(2),
            'duration_minutes' => 30, 'price_cents' => $price, 'payment_status' => 'unpaid', 'timezone' => 'UTC']);

        return [$s, $mentor, $student];
    }

    public function test_paying_a_session_records_provider_earnings_and_only_the_booking_student_can_pay(): void
    {
        $this->fakeStripe();
        [$s, $mentor, $student] = $this->booked();
        Sanctum::actingAs($this->user());
        $this->postJson('/api/v1/sessions/'.$s->id.'/pay')->assertNotFound();
        Sanctum::actingAs($student);
        $res = $this->postJson('/api/v1/sessions/'.$s->id.'/pay')->assertOk();
        $order = Order::findOrFail($res->json('order_id'));
        $this->assertSame('session', $order->kind);
        $this->assertSame(11800, $order->buyer_total_minor);
        $this->assertSame(500, $order->commission_minor, '5 % of the 100.00 price');
        $this->assertSame(9500, $order->provider_net_minor);
        $this->webhook('checkout.session.completed', $this->completed($order));
        $this->assertSame('paid', $s->fresh()->payment_status);
        $this->assertSame(9500, (int) ProviderLedgerEntry::where('provider_id', $mentor->id)->where('type', 'earning')->value('amount_minor'));
        $this->webhook('checkout.session.completed', $this->completed($order), 'evt_replayed_session');
        $this->assertSame(1, ProviderLedgerEntry::where('type', 'earning')->count());
        Sanctum::actingAs($mentor);
        $this->getJson('/api/v1/mentor/payouts')->assertOk()->assertJsonPath('data.payouts_enabled', false)->assertJsonPath('data.balances.0.pending', 9500);
        Sanctum::actingAs($student);
        $this->postJson('/api/v1/sessions/'.$s->id.'/pay')->assertStatus(422); // already paid
    }

    public function test_partial_then_full_refund_updates_status_reverses_commission_and_claws_back_the_provider(): void
    {
        $this->fakeStripe(['api.stripe.com/v1/refunds' => Http::sequence()->push(['id' => 're_1', 'status' => 'succeeded'])->push(['id' => 're_2', 'status' => 'succeeded'])]);
        [$s, $mentor, $student] = $this->booked();
        Sanctum::actingAs($student);
        $order = Order::findOrFail($this->postJson('/api/v1/sessions/'.$s->id.'/pay')->json('order_id'));
        $this->webhook('checkout.session.completed', $this->completed($order));
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/admin/orders/'.$order->id)->assertOk()->assertJsonPath('data.id', $order->id);
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/refund', ['amount_minor' => 5900, 'reason' => 'buyer_requested'])->assertStatus(422); // confirm is required
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/refund', ['amount_minor' => 5900, 'reason' => 'buyer_requested', 'confirm' => true])->assertOk()->assertJsonPath('data.refund.status', 'succeeded');
        $order->refresh();
        $this->assertSame('partially_refunded', $order->status);
        $this->assertSame(5900, $order->refunded_minor);
        $claw = ProviderLedgerEntry::where('type', 'refund_clawback')->first();
        $this->assertNotNull($claw);
        $this->assertSame(-4750, $claw->amount_minor, 'half of the 95.00 provider net');
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/refund', ['amount_minor' => 99999, 'reason' => 'buyer_requested', 'confirm' => true])->assertStatus(422);
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/refund', ['reason' => 'provider_cancelled', 'confirm' => true])->assertOk();
        $order->refresh();
        $this->assertSame('refunded', $order->status);
        $this->assertSame(11800, $order->refunded_minor);
        $this->assertSame('refunded', $s->fresh()->payment_status);
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/refund', ['reason' => 'buyer_requested', 'confirm' => true])->assertStatus(409);
        // a replayed Stripe refund event neither double-counts nor double-claws
        $this->webhook('charge.refunded', ['object' => 'charge', 'payment_intent' => 'pi_1', 'refunds' => ['data' => [['id' => 're_1', 'amount' => 5900, 'currency' => 'ils', 'status' => 'succeeded']]]]);
        $this->assertSame(11800, $order->fresh()->refunded_minor);
        $this->assertSame(2, ProviderLedgerEntry::where('type', 'refund_clawback')->count());
    }

    public function test_a_failed_stripe_refund_changes_nothing_and_non_admins_cannot_refund(): void
    {
        $this->fakeStripe(['api.stripe.com/v1/refunds' => Http::response(['error' => ['code' => 'charge_already_refunded', 'message' => 'x']], 400)]);
        [$s, $mentor, $student] = $this->booked();
        Sanctum::actingAs($student);
        $order = Order::findOrFail($this->postJson('/api/v1/sessions/'.$s->id.'/pay')->json('order_id'));
        $this->webhook('checkout.session.completed', $this->completed($order));
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/refund', ['reason' => 'buyer_requested', 'confirm' => true])->assertForbidden();
        Sanctum::actingAs($this->user('admin'));
        $this->postJson('/api/v1/admin/orders/'.$order->id.'/refund', ['reason' => 'buyer_requested', 'confirm' => true])->assertStatus(502);
        $this->assertSame(0, $order->fresh()->refunded_minor);
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertSame('failed', OrderRefund::first()->status);
    }

    // ---- history, invoices, reports, authorization

    public function test_history_and_invoices_are_private_and_admin_reports_add_up(): void
    {
        $this->fakeStripe();
        $a = $this->user();
        $b = $this->user();
        $oa = Order::findOrFail($this->checkout($a, $this->plan())->json('order_id'));
        $this->webhook('checkout.session.completed', $this->completed($oa));
        Sanctum::actingAs($a);
        $this->getJson('/api/v1/billing/history')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'paid');
        $this->getJson('/api/v1/billing/invoices/'.$oa->id)->assertOk()->assertJsonPath('data.breakdown.vat_minor', 630);
        Sanctum::actingAs($b);
        $this->getJson('/api/v1/billing/history')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/billing/invoices/'.$oa->id)->assertNotFound();
        $this->getJson('/api/v1/checkout/'.$oa->id)->assertNotFound();
        $this->getJson('/api/v1/admin/payments/report')->assertForbidden();
        $this->getJson('/api/v1/admin/payments/export')->assertForbidden();
        $this->getJson('/api/v1/admin/orders/'.$oa->id)->assertForbidden();
        Sanctum::actingAs($this->user('admin'));
        $rep = $this->getJson('/api/v1/admin/payments/report')->assertOk()->json('data');
        $this->assertSame(4130, $rep['by_currency'][0]['gross_minor']);
        $this->assertSame(630, $rep['by_currency'][0]['vat_minor']);
        $csv = $this->get('/api/v1/admin/payments/export')->assertOk()->streamedContent();
        $this->assertStringContainsString('TLM-', $csv);
        $this->getJson('/api/v1/admin/payments/payouts')->assertOk()->assertJsonPath('data.payouts_enabled', false);
        $this->getJson('/api/v1/admin/orders?kind=subscription&currency=ILS')->assertOk()->assertJsonPath('total', 1);
    }

    public function test_the_stripe_integration_is_registered_and_its_secrets_never_leave_the_server(): void
    {
        $admin = $this->user('admin');
        config(['integrations.owner_email' => $admin->email]);
        Sanctum::actingAs($admin);
        $detail = $this->getJson('/api/v1/admin/integrations/stripe')->assertOk()->json('data');
        $this->assertSame('stripe', $detail['key']);
        $names = array_column($detail['fields'], 'name');
        foreach (['test_secret_key', 'test_webhook_secret', 'test_publishable_key', 'live_secret_key', 'live_webhook_secret', 'live_publishable_key', 'active_mode'] as $f) {
            $this->assertContains($f, $names);
        }
        $this->assertStringNotContainsString('sk_test_abcdefgh12345678', json_encode($detail));
        $this->assertStringNotContainsString(self::WHSEC, json_encode($detail));
    }

    // ---- S-17 chat package payments and S-18 provider plan billing

    private function acceptedPaymentOffer(int $amount = 5000, ?int $messages = 20): array
    {
        $mentor = $this->user('mentor');
        $profile = MentorProfile::create(['user_id' => $mentor->id, 'slug' => 'c-'.$mentor->id, 'profession' => 'Tutor', 'verification_status' => 'approved', 'is_listed' => true, 'timezone' => 'UTC']);
        $student = $this->user();
        $conv = \App\Models\Conversation::create(['student_id' => $student->id, 'mentor_id' => $mentor->id, 'mentor_profile_id' => $profile->id]);
        $offer = \App\Models\ChatOffer::create(['conversation_id' => $conv->id, 'created_by' => $mentor->id, 'recipient_id' => $student->id, 'kind' => 'payment', 'status' => 'pending', 'title' => 'Extra help', 'price_cents' => $amount,
            'message_quantity' => $messages, 'currency' => 'ILS', 'expires_at' => now()->addDays(3)]);
        Sanctum::actingAs($student);
        $this->postJson('/api/v1/offers/'.$offer->id.'/accept')->assertOk();
        config(['billing.vat_mode' => 'exclusive', 'billing.vat_rate_bps' => 1800]); // the request above re-applied the saved platform settings

        return [$offer->fresh(), $mentor, $student];
    }

    public function test_an_accepted_chat_offer_is_paid_by_card_activates_the_package_and_books_the_provider_earning(): void
    {
        $this->fakeStripe(['api.stripe.com/v1/checkout/sessions' => Http::sequence()->push(['id' => 'cs_test_a', 'url' => 'https://checkout.stripe.com/a'])->push(['id' => 'cs_test_2', 'url' => 'https://checkout.stripe.com/b'])]);
        [$offer, $mentor, $student] = $this->acceptedPaymentOffer();
        $this->assertSame('pending_payment', $offer->package->status);
        Sanctum::actingAs($this->user());
        $this->postJson('/api/v1/offers/'.$offer->id.'/pay')->assertNotFound(); // only the recipient
        Sanctum::actingAs($student);
        $res = $this->postJson('/api/v1/offers/'.$offer->id.'/pay')->assertOk();
        $order = Order::findOrFail($res->json('order_id'));
        $this->assertSame('chat_package', $order->kind);
        $this->assertSame($offer->id, (int) $order->chat_offer_id);
        $this->assertSame(5900, $order->buyer_total_minor, '50.00 + 18 % VAT');
        $this->assertSame('pending_payment', $offer->package->fresh()->status, 'nothing is granted before the verified payment');
        $this->webhook('checkout.session.completed', $this->completed($order, ['amount_total' => 1]))->assertOk();
        $this->assertSame('pending_payment', $offer->package->fresh()->status, 'a wrong amount grants nothing');
        $order2 = Order::findOrFail($this->postJson('/api/v1/checkout/'.$order->id.'/retry')->assertOk()->json('order_id'));
        $this->webhook('checkout.session.completed', $this->completed($order2, ['id' => 'cs_test_2']))->assertOk();
        $this->assertSame('active', $offer->package->fresh()->status);
        $this->assertSame(0, $offer->package->fresh()->used_messages, 'no automatic message counting');
        $this->assertSame(1, \App\Models\ProviderLedgerEntry::where('provider_id', $mentor->id)->where('type', 'earning')->count());
        $this->postJson('/api/v1/offers/'.$offer->id.'/pay')->assertStatus(409); // already paid
        $this->getJson('/api/v1/conversations/'.$offer->conversation_id.'/offers')->assertOk()->assertJsonPath('data.0.paid', true)->assertJsonPath('data.0.can_pay', false);
        // a full refund cancels the package and claws the provider earning back
        $this->fakeStripe(['api.stripe.com/v1/refunds' => Http::sequence()->push(['id' => 're_c', 'status' => 'succeeded'])]);
        Sanctum::actingAs($this->user('admin'));
        $this->postJson('/api/v1/admin/orders/'.$order2->id.'/refund', ['reason' => 'chat_package', 'confirm' => true])->assertOk();
        $this->assertSame('cancelled', $offer->package->fresh()->status);
        $this->assertSame(1, \App\Models\ProviderLedgerEntry::where('provider_id', $mentor->id)->where('type', 'refund_clawback')->count());
    }

    public function test_chat_offer_payment_can_be_switched_off_by_the_administrator_setting(): void
    {
        $this->fakeStripe();
        [$offer, , $student] = $this->acceptedPaymentOffer();
        config(['billing.stripe.chat_packages' => false]);
        Sanctum::actingAs($student);
        $this->postJson('/api/v1/offers/'.$offer->id.'/pay')->assertStatus(403);
        $this->assertSame(0, Order::where('kind', 'chat_package')->count() - Order::where('kind', 'chat_package')->where('status', 'failed')->count());
    }

    public function test_a_provider_buys_only_provider_plans_and_the_provider_plan_ends_with_the_subscription(): void
    {
        $this->fakeStripe();
        $provider = $this->user('mentor');
        $provider->forceFill(['provider_plan_active' => false, 'provider_plan_activated_at' => null])->save();
        $studentPlan = $this->plan('student');
        $providerPlan = $this->plan('pro-provider');
        $providerPlan->forceFill(['audience' => 'provider'])->save();
        $this->checkout($provider, $studentPlan)->assertStatus(422)->assertJsonPath('code', 'PLAN_NOT_FOR_YOU');
        $this->checkout($this->user(), $providerPlan)->assertStatus(422); // a student cannot buy a provider plan
        $order = Order::findOrFail($this->checkout($provider, $providerPlan)->assertOk()->json('order_id'));
        $this->assertFalse((bool) $provider->fresh()->provider_plan_active);
        $this->webhook('checkout.session.completed', $this->completed($order))->assertOk();
        $this->assertTrue((bool) $provider->fresh()->provider_plan_active);
        $this->assertSame('test', Subscription::first()->stripe_mode);
        $this->webhook('customer.subscription.deleted', ['id' => 'sub_1', 'status' => 'canceled'])->assertOk();
        $this->assertSame('canceled', Subscription::first()->status);
        $this->assertFalse((bool) $provider->fresh()->provider_plan_active);
        // the public student pricing list never shows provider plans
        $ids = collect($this->getJson('/api/v1/plans')->json('data'))->pluck('id');
        $this->assertNotContains($providerPlan->id, $ids);
        $this->assertContains($providerPlan->id, collect($this->getJson('/api/v1/plans?audience=provider')->json('data'))->pluck('id'));
    }

    public function test_the_admin_report_never_adds_test_and_live_money_together(): void
    {
        $u = $this->user();
        foreach (['test', 'live'] as $mode) {
            Order::create(['user_id' => $u->id, 'plan_id' => null, 'amount_cents' => 1000, 'currency' => 'ILS', 'status' => 'paid', 'provider' => 'stripe', 'kind' => 'session', 'buyer_total_minor' => 1000, 'mode' => $mode, 'paid_at' => now()]);
        }
        Sanctum::actingAs($this->user('admin'));
        $rows = $this->getJson('/api/v1/admin/payments/report')->assertOk()->json('data.by_currency');
        $this->assertCount(2, $rows);
        $this->assertEqualsCanonicalizing(['test', 'live'], array_column($rows, 'mode'));
        $this->assertSame([1000, 1000], array_column($rows, 'gross_minor'));
        $this->assertCount(1, $this->getJson('/api/v1/admin/payments/report?mode=live')->json('data.by_currency'));
    }

    // ---- test and live environments in Admin > Integrations

    private function stripeContext(array $over = []): \App\Integrations\Services\TestContext
    {
        $values = $over + ['active_mode' => 'test', 'test_secret_key' => 'sk_test_abcdefgh12345678', 'test_webhook_secret' => self::WHSEC, 'live_secret_key' => 'sk_live_abcdefgh12345678', 'live_webhook_secret' => 'whsec_livesecret0000', 'timeout' => 20];

        return new \App\Integrations\Services\TestContext($values, [$values['test_secret_key'], $values['live_secret_key'], self::WHSEC, 'whsec_livesecret0000'], app(EndpointGuard::class));
    }

    public function test_each_environment_is_checked_and_verified_on_its_own_and_live_stays_blocked_until_approved(): void
    {
        $provider = app(\App\Integrations\Registry\IntegrationRegistry::class)->get('stripe');
        $admin = $this->user('admin');
        config(['services.stripe.live.secret_key' => 'sk_live_abcdefgh12345678', 'services.stripe.live.webhook_secret' => 'whsec_livesecret0000']);
        Http::fake([
            'api.stripe.com/v1/balance' => Http::sequence()->push(['object' => 'balance', 'livemode' => false])->push(['object' => 'balance', 'livemode' => false])->push(['object' => 'balance', 'livemode' => true]),
        ]);
        $r = $provider->runFunctional('connection_check', $this->stripeContext(), ['mode' => 'test'], $admin);
        $this->assertTrue(\App\Services\Stripe\StripeEnvironment::verified('test', 'connection'));
        $this->assertFalse(\App\Services\Stripe\StripeEnvironment::verified('live', 'connection'));
        // live: refused before anything is sent while the owner has not approved live payments
        $live = $provider->runFunctional('connection_check', $this->stripeContext(), ['mode' => 'live'], $admin);
        $this->assertSame('permission_denied', $live->status->value ?? $live->status);
        Http::assertSentCount(1); // only the test check reached Stripe
        $this->assertFalse(\App\Services\Stripe\StripeEnvironment::verified('live', 'connection'));
        // approved: a live key that Stripe reports as test-mode is rejected; a real live balance verifies the live environment
        config(['services.stripe.live_allowed' => true]);
        $provider->runFunctional('connection_check', $this->stripeContext(), ['mode' => 'live'], $admin);
        $this->assertFalse(\App\Services\Stripe\StripeEnvironment::verified('live', 'connection'));
        $provider->runFunctional('connection_check', $this->stripeContext(), ['mode' => 'live'], $admin);
        $this->assertTrue(\App\Services\Stripe\StripeEnvironment::verified('live', 'connection'));
        // a different live key does not inherit the verification
        config(['services.stripe.live.secret_key' => 'sk_live_zzzzzzzz99999999', 'services.stripe.live.webhook_secret' => 'whsec_livesecret0000']);
        $this->assertFalse(\App\Services\Stripe\StripeEnvironment::verified('live', 'connection'));
        $env = collect($provider->environments())->keyBy('id');
        $this->assertTrue($env['test']['selected']);
        $this->assertContains('live_connection_unverified', $env['live']['blockers']);
    }

    public function test_a_key_of_the_wrong_environment_is_refused_in_the_form_and_the_selected_environment_needs_its_credentials(): void
    {
        $provider = app(\App\Integrations\Registry\IntegrationRegistry::class)->get('stripe');
        $errors = $provider->extraValidation(['test_secret_key' => 'sk_live_abcdefgh12345678', 'live_publishable_key' => 'pk_test_abcdefgh12345678', 'active_mode' => 'live']);
        $this->assertArrayHasKey('test_secret_key', $errors);
        $this->assertArrayHasKey('live_publishable_key', $errors);
        $this->assertArrayHasKey('live_secret_key', $errors);
        $this->assertArrayHasKey('live_webhook_secret', $errors);
        $this->assertSame([], $provider->extraValidation(['test_secret_key' => 'sk_test_abcdefgh12345678', 'active_mode' => 'test']));
    }

    public function test_connect_payouts_are_refused_while_disabled_and_nothing_is_sent_to_stripe(): void
    {
        Http::fake();
        $mentor = $this->user('mentor');
        Sanctum::actingAs($mentor);
        $this->assertFalse((bool) config('billing.payouts.enabled'));
        $this->postJson('/api/v1/mentor/payouts/onboarding')->assertStatus(409)->assertJsonPath('blockers.0', 'payouts_disabled');
        $svc = app(\App\Services\Stripe\ProviderPayoutService::class);
        try {
            $svc->transferAvailable($mentor, 'USD');
            $this->fail('A transfer must be refused while payouts are disabled.');
        } catch (\App\Services\Stripe\StripeApiException) {
        }
        Http::assertNothingSent();
        Sanctum::actingAs($this->user());
        $this->postJson('/api/v1/mentor/payouts/onboarding')->assertForbidden();
    }

    public function test_when_the_owner_enables_payouts_onboarding_and_one_idempotent_transfer_work_per_environment(): void
    {
        config(['billing.payouts.enabled' => true, 'billing.payouts.hold_days' => 0]);
        Http::fake([
            'api.stripe.com/v1/accounts' => Http::response(['id' => 'acct_test_1', 'country' => 'US']),
            'api.stripe.com/v1/account_links' => Http::response(['url' => 'https://connect.stripe.com/setup/x']),
            'api.stripe.com/v1/transfers' => Http::response(['id' => 'tr_1']),
        ]);
        [$s, $mentor, $student] = $this->booked();
        ProviderLedgerEntry::create(['provider_id' => $mentor->id, 'order_id' => null, 'type' => 'earning', 'amount_minor' => 9500, 'currency' => 'USD', 'status' => 'pending', 'available_at' => now()->subMinute(), 'entry_key' => 'seed-1']);
        Sanctum::actingAs($mentor);
        $this->postJson('/api/v1/mentor/payouts/onboarding')->assertOk()->assertJsonPath('data.url', 'https://connect.stripe.com/setup/x');
        $svc = app(\App\Services\Stripe\ProviderPayoutService::class);
        try {
            $svc->transferAvailable($mentor, 'USD');
            $this->fail('An account that has not finished onboarding must not be paid.');
        } catch (\App\Services\Stripe\StripeApiException) {
        }
        $this->assertTrue($svc->syncAccount(['id' => 'acct_test_1', 'details_submitted' => true, 'payouts_enabled' => true, 'charges_enabled' => true, 'country' => 'US'], 'test'));
        $this->assertFalse($svc->syncAccount(['id' => 'acct_test_1', 'details_submitted' => true, 'payouts_enabled' => true], 'live'), 'a live event never touches a test account');
        $this->assertSame(9500, $svc->transferAvailable($mentor, 'USD'));
        $this->assertSame(0, $svc->transferAvailable($mentor, 'USD'), 'nothing left, no second transfer');
        $this->assertSame(1, ProviderLedgerEntry::where('type', 'payout')->count());
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/transfers') && $r['amount'] === 9500 && $r['destination'] === 'acct_test_1' && $r->hasHeader('Idempotency-Key'));
    }

    private function activePayoutProvider(): User
    {
        config(['billing.payouts.enabled' => true, 'billing.payouts.hold_days' => 0]);
        $m = $this->user('mentor');
        \App\Models\ProviderPayoutAccount::create(['user_id' => $m->id, 'stripe_mode' => 'test', 'stripe_account_id' => 'acct_T', 'status' => 'active', 'payouts_enabled' => true, 'details_submitted' => true]);
        \App\Models\ProviderPayoutAccount::create(['user_id' => $m->id, 'stripe_mode' => 'live', 'stripe_account_id' => 'acct_L', 'status' => 'active', 'payouts_enabled' => true, 'details_submitted' => true]);
        ProviderLedgerEntry::create(['provider_id' => $m->id, 'type' => 'earning', 'amount_minor' => 9500, 'currency' => 'USD', 'status' => 'pending', 'available_at' => now()->subMinute(), 'entry_key' => 'e-'.$m->id]);
        ProviderLedgerEntry::create(['provider_id' => $m->id, 'type' => 'earning', 'amount_minor' => 700, 'currency' => 'USD', 'status' => 'pending', 'available_at' => now()->addDays(3), 'entry_key' => 'f-'.$m->id]);

        return $m;
    }

    public function test_connect_payout_endpoints_need_a_provider_and_a_provider_only_sees_their_own_ledger(): void
    {
        Http::fake();
        $this->postJson('/api/v1/mentor/payouts/onboarding')->assertUnauthorized();
        $this->getJson('/api/v1/mentor/payouts')->assertUnauthorized();
        Sanctum::actingAs($this->user());
        $this->postJson('/api/v1/mentor/payouts/onboarding')->assertForbidden();
        $this->getJson('/api/v1/mentor/payouts')->assertForbidden();
        $a = $this->activePayoutProvider();
        $b = $this->user('mentor');
        Sanctum::actingAs($b);
        $this->getJson('/api/v1/mentor/payouts')->assertOk()->assertJsonCount(0, 'data.entries')->assertJsonCount(0, 'data.balances');
        Sanctum::actingAs($a);
        $this->getJson('/api/v1/mentor/payouts')->assertOk()->assertJsonPath('data.balances.0.available', 9500)->assertJsonPath('data.balances.0.pending', 700);
        Http::assertNothingSent();
    }

    public function test_a_transfer_pays_only_the_available_balance_to_the_account_of_the_active_environment(): void
    {
        $m = $this->activePayoutProvider();
        Http::fake(['api.stripe.com/v1/transfers' => Http::response(['id' => 'tr_1'])]);
        $svc = app(\App\Services\Stripe\ProviderPayoutService::class);
        $this->assertSame(9500, $svc->transferAvailable($m, 'USD'), 'the 7.00 still on hold is not paid');
        Http::assertSent(fn ($r) => $r['destination'] === 'acct_T' && $r['amount'] === 9500 && $r['currency'] === 'usd');
        Http::assertNotSent(fn ($r) => ($r['destination'] ?? null) === 'acct_L');
        $row = ProviderLedgerEntry::where('type', 'payout')->firstOrFail();
        $this->assertSame('paid', $row->status);
        $this->assertSame('tr_1', $row->stripe_transfer_id);
        $this->assertSame(0, $svc->transferAvailable($m, 'USD'));
        $this->assertSame(['pending' => 700, 'available' => 0, 'paid_out' => 9500, 'currency' => 'USD'], app(\App\Services\Stripe\ProviderLedger::class)->balance($m->id, 'USD'));
        // another provider's money is never touched
        $other = $this->user('mentor');
        $this->expectException(\App\Services\Stripe\StripeApiException::class); // no payout account of their own
        $svc->transferAvailable($other, 'USD');
    }

    public function test_an_ambiguous_stripe_failure_keeps_one_pending_payout_and_the_retry_reuses_its_key_and_amount(): void
    {
        $m = $this->activePayoutProvider();
        $svc = app(\App\Services\Stripe\ProviderPayoutService::class);
        Http::fake(['api.stripe.com/v1/transfers' => Http::sequence()->pushFailedConnection()->push(['error' => ['message' => 'x']], 500)->push(['id' => 'tr_9'])->push(['id' => 'tr_10'])]);
        foreach ([1, 2] as $_) {
            try {
                $svc->transferAvailable($m, 'USD');
                $this->fail('the first two attempts fail ambiguously');
            } catch (\Throwable) {
            }
        }
        $this->assertSame(1, ProviderLedgerEntry::where('type', 'payout')->count());
        $this->assertSame('pending', ProviderLedgerEntry::where('type', 'payout')->value('status'));
        // new earnings arrive meanwhile: the pending payout keeps its ORIGINAL amount
        ProviderLedgerEntry::create(['provider_id' => $m->id, 'type' => 'earning', 'amount_minor' => 1000, 'currency' => 'USD', 'status' => 'pending', 'available_at' => now()->subSecond(), 'entry_key' => 'late-'.$m->id]);
        $this->assertSame(9500, $svc->transferAvailable($m, 'USD'));
        $keys = [];
        Http::assertSentCount(3);
        Http::assertSent(function ($r) use (&$keys) { $keys[] = $r->header('Idempotency-Key')[0] ?? ''; return true; });
        $this->assertCount(1, array_unique($keys), 'every attempt carried the same idempotency key');
        $this->assertSame('paid', ProviderLedgerEntry::where('type', 'payout')->value('status'));
        $this->assertSame(1000, $svc->transferAvailable($m, 'USD'), 'the late earning is paid by its own, new transfer');
        $this->assertSame(2, ProviderLedgerEntry::where('type', 'payout')->count());
    }

    public function test_a_definite_stripe_refusal_releases_the_reserved_balance_for_a_new_attempt(): void
    {
        $m = $this->activePayoutProvider();
        $svc = app(\App\Services\Stripe\ProviderPayoutService::class);
        Http::fake(['api.stripe.com/v1/transfers' => Http::sequence()->push(['error' => ['code' => 'balance_insufficient', 'message' => 'x']], 400)->push(['id' => 'tr_2'])]);
        try {
            $svc->transferAvailable($m, 'USD');
            $this->fail('refused');
        } catch (\App\Services\Stripe\StripeApiException $e) {
            $this->assertSame(400, $e->status);
        }
        $this->assertSame('failed', ProviderLedgerEntry::where('type', 'payout')->value('status'));
        $this->assertSame(9500, app(\App\Services\Stripe\ProviderLedger::class)->balance($m->id, 'USD')['available'], 'a failed payout reserves nothing');
        $this->assertSame(9500, $svc->transferAvailable($m, 'USD'));
        $this->assertSame(['failed', 'paid'], ProviderLedgerEntry::where('type', 'payout')->orderBy('id')->pluck('status')->all());
    }

    public function test_the_seeded_service_provider_plan_is_a_provider_plan_and_the_backfill_fixes_an_old_database(): void
    {
        $this->seed(\Database\Seeders\PlanSeeder::class);
        $this->assertSame('provider', Plan::where('code', 'provider')->value('audience'));
        $this->assertSame('student', Plan::where('code', 'student')->value('audience'));
        // an old database: the provider plan carries the column default
        Plan::where('code', 'provider')->update(['audience' => 'student']);
        Plan::where('code', 'student')->update(['audience' => 'student']);
        (require base_path('database/migrations/2026_12_14_100000_provider_plan_audience_backfill.php'))->up();
        $this->assertSame('provider', Plan::where('code', 'provider')->value('audience'));
        $this->assertSame('student', Plan::where('code', 'student')->value('audience'));
        $studentPlan = Plan::where('code', 'provider')->firstOrFail();
        Sanctum::actingAs($this->user());
        $this->getJson('/api/v1/billing/plan-quote?plan_id='.$studentPlan->id.'&interval=monthly&currency=USD')->assertStatus(422)->assertJsonPath('code', 'PLAN_NOT_FOR_YOU');
        $this->assertNotContains('provider', collect($this->getJson('/api/v1/plans')->json('data'))->pluck('code')->all());
    }
}
