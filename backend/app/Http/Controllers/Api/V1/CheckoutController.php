<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CheckoutRequest;
use App\Models\MentorSession;
use App\Models\Order;
use App\Models\Plan;
use App\Services\PaymentService;
use App\Services\Stripe\OrderPresenter;
use App\Services\Stripe\StripeApi;
use App\Services\Stripe\StripeEnvironment;
use App\Services\Stripe\StripeApiException;
use App\Services\Stripe\StripeCheckoutService;
use App\Services\Stripe\StripeEventProcessor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CheckoutController extends Controller
{
    public function __construct(private PaymentService $paymentService, private StripeCheckoutService $stripe) {}

    public function store(CheckoutRequest $request): JsonResponse
    {
        $plan = Plan::public()->findOrFail($request->plan_id); // draft and archived plans cannot be bought
        $input = $request->validate(['interval' => ['sometimes', 'in:monthly,yearly'], 'currency' => ['sometimes', 'in:USD,ILS']]);

        // Fake mode (opt-in, never in production) keeps the old demo flow; otherwise Stripe, otherwise nothing can take payment.
        if (! $this->paymentService->fakePaymentsEnabled()) {
            if (! $this->stripe->ready()) {
                return $this->paymentsUnavailable();
            }

            return $this->stripeResponse(fn () => $this->stripe->startSubscription(
                $request->user(), $plan, $input['interval'] ?? 'monthly', $input['currency'] ?? (string) config('billing.default_currency', 'ILS'),
            ));
        }

        $order = $this->paymentService->createCheckoutSession($request->user(), $plan);

        return response()->json([
            'message' => 'Checkout session created',
            'order_id' => $order->id,
            'checkout_url' => url("/api/v1/checkout/{$order->id}/confirm"),
            'order' => ['id' => $order->id, 'amount_cents' => $order->amount_cents, 'currency' => $order->currency, 'status' => $order->status, 'provider' => $order->provider, 'checkout_url' => url("/api/v1/checkout/{$order->id}/confirm")],
        ]);
    }

    /** Student pays for a booked provider session. */
    public function paySession(Request $request, int $id): JsonResponse
    {
        $session = MentorSession::where('student_id', $request->user()->id)->findOrFail($id);
        if (! $this->stripe->ready()) {
            return $this->paymentsUnavailable();
        }

        return $this->stripeResponse(fn () => $this->stripe->startSession($request->user(), $session));
    }

    /** The student pays an accepted payment offer from a chat (message package or additional-payment request). */
    public function payOffer(Request $request, int $id): JsonResponse
    {
        $offer = \App\Models\ChatOffer::where('recipient_id', $request->user()->id)->findOrFail($id);
        if (! $this->stripe->ready()) {
            return $this->paymentsUnavailable();
        }

        return $this->stripeResponse(fn () => $this->stripe->startChatOffer($request->user(), $offer));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $order = Order::where('user_id', $request->user()->id)->with(['plan', 'session'])->findOrFail($id);
        $this->sync($order);

        return response()->json(['data' => OrderPresenter::present($order->fresh(['plan', 'session']))]);
    }

    public function retry(Request $request, int $id): JsonResponse
    {
        $old = Order::where('user_id', $request->user()->id)->findOrFail($id);
        if (! $this->stripe->ready()) {
            return $this->paymentsUnavailable();
        }

        return $this->stripeResponse(fn () => $this->stripe->retry($old));
    }

    /** The buyer abandons a pending Stripe payment: the open Stripe page is expired, nothing is charged. */
    public function cancel(Request $request, int $id): JsonResponse
    {
        $order = Order::where('user_id', $request->user()->id)->findOrFail($id);
        if ($order->status === 'pending' && $order->provider === 'stripe') {
            if ($order->stripe_session_id && StripeEnvironment::canManage((string) $order->mode)) {
                try {
                    StripeApi::fromConfig((string) $order->mode)->expireCheckoutSession($order->stripe_session_id);
                } catch (StripeApiException) {
                    // already expired or completed: the sync below settles the real state
                }
            }
            $order->update(['status' => 'canceled']);
            $this->sync($order->fresh());
        }

        return response()->json(['data' => OrderPresenter::present($order->fresh(['plan', 'session']))]);
    }

    public function confirm(Request $request, int $id): JsonResponse
    {
        $order = Order::where('user_id', $request->user()->id)->findOrFail($id);

        if ($order->provider === 'stripe') { // Stripe is confirmed by its webhook; this only re-checks with Stripe
            $this->sync($order);

            return response()->json(['message' => 'Payment status refreshed', 'order' => ['id' => $order->id, 'status' => $order->fresh()->status]]);
        }

        if ($order->status !== 'pending') {
            return response()->json(['message' => 'Order already processed', 'code' => 'ORDER_NOT_PENDING'], 400);
        }

        if (! $this->paymentService->paymentsAvailable()) {
            return $this->paymentsUnavailable();
        }

        if ($this->paymentService->confirmPayment($order)) {
            return response()->json(['message' => 'Payment confirmed', 'order' => ['id' => $order->id, 'status' => $order->fresh()->status]]);
        }

        return response()->json(['message' => 'Payment confirmation failed', 'code' => 'CONFIRMATION_FAILED'], 400);
    }

    /** If the webhook is late, ask Stripe once and apply the SAME idempotent handler. */
    private function sync(Order $order): void
    {
        if ($order->provider !== 'stripe' || ! in_array($order->status, ['pending', 'canceled'], true) || ! $order->stripe_session_id || ! StripeEnvironment::canManage((string) $order->mode)) {
            return;
        }
        try {
            $s = StripeApi::fromConfig((string) $order->mode)->retrieveCheckoutSession($order->stripe_session_id);
        } catch (StripeApiException) {
            return;
        }
        app(StripeEventProcessor::class)->handle(['id' => 'sync', 'livemode' => $order->mode === 'live', 'type' => ($s['status'] ?? '') === 'complete' ? 'checkout.session.completed' : (($s['status'] ?? '') === 'expired' ? 'checkout.session.expired' : 'noop'), 'data' => ['object' => $s]]);
    }

    private function stripeResponse(\Closure $make): JsonResponse
    {
        try {
            $order = $make();
        } catch (StripeApiException $e) {
            $client = in_array($e->status, [403, 404, 409, 422], true) ? $e->status : 502;

            return response()->json(['message' => $client === 502 ? 'The payment provider could not start the payment. Please try again.' : $e->getMessage(), 'code' => strtoupper($e->stripeCode ?: 'PAYMENT_PROVIDER_ERROR')], $client);
        }
        $url = (string) $order->getAttribute('checkout_url');

        return response()->json([
            'message' => 'Checkout session created',
            'order_id' => $order->id,
            'checkout_url' => $url,
            'order' => ['id' => $order->id, 'amount_cents' => $order->buyer_total_minor, 'currency' => $order->currency, 'status' => $order->status, 'provider' => 'stripe', 'checkout_url' => $url],
        ]);
    }

    private function paymentsUnavailable(): JsonResponse
    {
        return response()->json(['message' => 'Payments are currently unavailable', 'code' => 'PAYMENTS_UNAVAILABLE'], 503);
    }
}
