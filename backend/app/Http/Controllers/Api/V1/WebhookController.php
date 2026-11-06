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

    public const SIGNATURE_HEADER = 'X-Talimi-Signature';

    public function payments(Request $request): JsonResponse
    {
        // Disabled unless a shared secret is provisioned: an unauthenticated
        // caller must never be able to mark orders paid.
        $secret = config('services.payments.webhook_secret');
        if (blank($secret)) {
            return response()->json(['message' => 'Not Found'], 404);
        }

        $signature = (string) $request->header(self::SIGNATURE_HEADER, '');
        $expected = hash_hmac('sha256', $request->getContent(), (string) $secret);

        if ($signature === '' || ! hash_equals($expected, strtolower($signature))) {
            \Log::warning('Payment webhook rejected: invalid signature', ['ip' => $request->ip()]);

            return response()->json([
                'message' => 'Invalid signature',
                'code' => 'INVALID_SIGNATURE',
            ], 401);
        }

        $payload = $request->all();

        \Log::info('Payment webhook received', ['event' => $request->event, 'payment_id' => $payload['payment_id'] ?? null]);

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
