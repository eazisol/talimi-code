<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * AUD-P1-002 / AUD-P1-003 / AUD-P1-006: payment webhook authentication,
 * fake-payment defaults, and no committed credential defaults.
 */
class PaymentSecurityTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK = '/api/v1/public/webhooks/payments';

    private User $user;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response(['ok' => true])]);

        $this->plan = Plan::create([
            'code' => 'student',
            'name' => 'Student',
            'price_cents' => 999,
            'interval' => 'monthly',
            'features' => ['uploads_per_month' => 50],
        ]);

        $this->user = User::factory()->create(['role' => 'student']);
    }

    private function pendingOrder(string $ref = 'fake_ref_123'): Order
    {
        return Order::create([
            'user_id' => $this->user->id,
            'plan_id' => $this->plan->id,
            'amount_cents' => 999,
            'currency' => 'USD',
            'status' => 'pending',
            'provider' => 'fake',
            'provider_ref' => $ref,
        ]);
    }

    private function postWebhook(array $payload, ?string $signature)
    {
        $body = json_encode($payload);
        $headers = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ];
        if ($signature !== null) {
            $headers['HTTP_X_TALIMI_SIGNATURE'] = $signature;
        }

        return $this->call('POST', self::WEBHOOK, [], [], [], $headers, $body);
    }

    private function assertOrderUntouched(Order $order): void
    {
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(0, Subscription::count());
    }

    // ---- P1-003: webhook -------------------------------------------------

    public function test_webhook_is_disabled_when_no_secret_is_configured(): void
    {
        config(['services.payments.fake' => true, 'services.payments.webhook_secret' => null]);
        $order = $this->pendingOrder();

        $this->postWebhook(['event' => 'payment.completed', 'payment_id' => 'fake_ref_123'], null)
            ->assertNotFound();

        $this->assertOrderUntouched($order);
    }

    public function test_webhook_rejects_missing_signature(): void
    {
        config(['services.payments.fake' => true, 'services.payments.webhook_secret' => 'whsec_test']);
        $order = $this->pendingOrder();

        $this->postWebhook(['event' => 'payment.completed', 'payment_id' => 'fake_ref_123'], null)
            ->assertUnauthorized()
            ->assertJsonPath('code', 'INVALID_SIGNATURE');

        $this->assertOrderUntouched($order);
    }

    public function test_webhook_rejects_invalid_signature(): void
    {
        config(['services.payments.fake' => true, 'services.payments.webhook_secret' => 'whsec_test']);
        $order = $this->pendingOrder();
        $payload = ['event' => 'payment.completed', 'payment_id' => 'fake_ref_123'];

        // Signed with the wrong secret.
        $this->postWebhook($payload, hash_hmac('sha256', json_encode($payload), 'wrong'))
            ->assertUnauthorized();

        $this->assertOrderUntouched($order);
    }

    public function test_webhook_rejects_signature_for_a_different_body(): void
    {
        config(['services.payments.fake' => true, 'services.payments.webhook_secret' => 'whsec_test']);
        $order = $this->pendingOrder();

        $signed = hash_hmac('sha256', json_encode(['event' => 'noop']), 'whsec_test');

        $this->postWebhook(['event' => 'payment.completed', 'payment_id' => 'fake_ref_123'], $signed)
            ->assertUnauthorized();

        $this->assertOrderUntouched($order);
    }

    public function test_webhook_with_valid_signature_keeps_existing_behaviour(): void
    {
        config(['services.payments.fake' => true, 'services.payments.webhook_secret' => 'whsec_test']);
        $order = $this->pendingOrder();
        $payload = ['event' => 'payment.completed', 'payment_id' => 'fake_ref_123'];

        $this->postWebhook($payload, hash_hmac('sha256', json_encode($payload), 'whsec_test'))
            ->assertOk()
            ->assertJsonPath('received', true);

        $this->assertSame('paid', $order->fresh()->status);
        $this->assertSame(1, Subscription::where('user_id', $this->user->id)->count());
    }

    // ---- P1-006: fake payments --------------------------------------------

    public function test_fake_payments_default_to_off_in_config_file(): void
    {
        $source = file_get_contents(config_path('services.php'));

        $this->assertMatchesRegularExpression("/env\\('PAYMENTS_FAKE',\\s*false\\)/", $source);
        $this->assertDoesNotMatchRegularExpression("/env\\('PAYMENTS_FAKE',\\s*true\\)/", $source);
    }

    public function test_checkout_without_payment_provider_does_not_grant_a_plan(): void
    {
        config(['services.payments.fake' => false]);
        Sanctum::actingAs($this->user);

        $this->postJson('/api/v1/checkout', ['plan_id' => $this->plan->id])
            ->assertStatus(503)
            ->assertJsonPath('code', 'PAYMENTS_UNAVAILABLE');

        $this->assertSame(0, Order::count());
        $this->assertSame(0, Subscription::count());
    }

    public function test_confirm_without_payment_provider_does_not_grant_a_plan(): void
    {
        config(['services.payments.fake' => false]);
        Sanctum::actingAs($this->user);
        $order = $this->pendingOrder();

        $this->postJson("/api/v1/checkout/{$order->id}/confirm")
            ->assertStatus(503);

        $this->assertOrderUntouched($order);
    }

    public function test_fake_payments_are_refused_in_production_even_if_enabled(): void
    {
        config(['services.payments.fake' => true]);
        $this->app['env'] = 'production';

        try {
            $service = app(PaymentService::class);
            $this->assertFalse($service->fakePaymentsEnabled());

            $order = $this->pendingOrder();
            $this->assertFalse($service->confirmPayment($order));
            $this->assertOrderUntouched($order);
        } finally {
            $this->app['env'] = 'testing';
        }
    }

    public function test_fake_payments_flow_still_works_when_explicitly_enabled_outside_production(): void
    {
        config(['services.payments.fake' => true]);
        Sanctum::actingAs($this->user);

        $orderId = $this->postJson('/api/v1/checkout', ['plan_id' => $this->plan->id])
            ->assertOk()
            ->assertJsonPath('order.provider', 'fake')
            ->json('order.id');

        $this->postJson("/api/v1/checkout/{$orderId}/confirm")
            ->assertOk()
            ->assertJsonPath('order.status', 'paid');

        $this->assertSame(1, Subscription::where('user_id', $this->user->id)->count());
    }

    // ---- P1-002: no committed credential defaults -------------------------

    public function test_services_config_contains_no_hardcoded_api_key(): void
    {
        $source = file_get_contents(config_path('services.php'));

        $this->assertDoesNotMatchRegularExpression('/[a-f0-9]{32}/i', $source);
        $this->assertMatchesRegularExpression("/env\\('TALIMI_EMAIL_API_KEY',\\s*''\\)/", $source);
    }

    public function test_env_example_contains_no_real_email_api_key(): void
    {
        $source = file_get_contents(base_path('.env.example'));

        $this->assertDoesNotMatchRegularExpression('/[a-f0-9]{32}/i', $source);
        $this->assertMatchesRegularExpression('/^TALIMI_EMAIL_API_KEY=\s*$/m', $source);
    }

    public function test_email_is_skipped_when_api_key_is_empty(): void
    {
        config(['services.talimi_email.enabled' => true, 'services.talimi_email.api_key' => '']);
        Http::fake();

        app(\App\Services\EmailService::class)->sendEmail('<p>hi</p>', 'someone@example.com', 'Subject');

        Http::assertNothingSent();
    }
}
