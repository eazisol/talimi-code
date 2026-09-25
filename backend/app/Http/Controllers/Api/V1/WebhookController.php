<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WebhookController extends Controller
{
    public function __construct(private PaymentService $paymentService) {}

    public function payments(Request $request): JsonResponse
    {
        // Stub implementation for payment webhooks
        // In production, verify webhook signature and process accordingly

        $payload = $request->all();

        \Log::info('Payment webhook received', $payload);

        // Handle different event types
        switch ($request->event ?? 'payment.completed') {
            case 'payment.completed':
                $this->handlePaymentCompleted($payload);
                break;

            case 'subscription.canceled':
                $this->handleSubscriptionCanceled($payload);
                break;

            default:
                \Log::info('Unhandled webhook event', ['event' => $request->event]);
        }

        return response()->json(['received' => true]);
    }

    private function handlePaymentCompleted(array $payload): void
    {
        $providerRef = $payload['payment_id'] ?? null;

        if ($providerRef) {
            $order = Order::where('provider_ref', $providerRef)->first();
            if ($order && $order->status === 'pending') {
                $this->paymentService->confirmPayment($order);
            }
        }
    }

    private function handleSubscriptionCanceled(array $payload): void
    {
        // Handle subscription cancellation
    }
}
