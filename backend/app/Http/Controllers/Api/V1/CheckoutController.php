<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CheckoutRequest;
use App\Models\Order;
use App\Models\Plan;
use App\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CheckoutController extends Controller
{
    public function __construct(private PaymentService $paymentService) {}

    public function store(CheckoutRequest $request): JsonResponse
    {
        $plan = Plan::public()->findOrFail($request->plan_id); // draft and archived plans cannot be bought

        // No real PSP is integrated; without fake mode nothing can take payment,
        // so refuse instead of creating an order that can never be paid.
        if (! $this->paymentService->paymentsAvailable()) {
            return $this->paymentsUnavailable();
        }

        $order = $this->paymentService->createCheckoutSession($request->user(), $plan);

        return response()->json([
            'message' => 'Checkout session created',
            'order' => [
                'id' => $order->id,
                'amount_cents' => $order->amount_cents,
                'currency' => $order->currency,
                'status' => $order->status,
                'provider' => $order->provider,
                'checkout_url' => $this->getCheckoutUrl($order),
            ],
        ]);
    }

    public function confirm(Request $request, int $id): JsonResponse
    {
        $order = Order::where('user_id', $request->user()->id)->findOrFail($id);

        if ($order->status !== 'pending') {
            return response()->json([
                'message' => 'Order already processed',
                'code' => 'ORDER_NOT_PENDING'
            ], 400);
        }

        if (! $this->paymentService->paymentsAvailable()) {
            return $this->paymentsUnavailable();
        }

        $success = $this->paymentService->confirmPayment($order);

        if ($success) {
            return response()->json([
                'message' => 'Payment confirmed',
                'order' => [
                    'id' => $order->id,
                    'status' => $order->fresh()->status,
                ],
            ]);
        }

        return response()->json([
            'message' => 'Payment confirmation failed',
            'code' => 'CONFIRMATION_FAILED'
        ], 400);
    }

    private function paymentsUnavailable(): JsonResponse
    {
        return response()->json([
            'message' => 'Payments are currently unavailable',
            'code' => 'PAYMENTS_UNAVAILABLE',
        ], 503);
    }

    private function getCheckoutUrl(Order $order): string
    {
        if ($order->provider === 'fake') {
            return url("/api/v1/checkout/{$order->id}/confirm");
        }

        // In production, return actual payment provider URL
        return url("/api/v1/checkout/{$order->id}/confirm");
    }
}
