<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\StripeEvent;
use App\Services\Stripe\StripeApi;
use App\Services\Stripe\StripeEnvironment;
use App\Services\Stripe\StripeEventProcessor;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * POST /api/v1/webhooks/stripe
 *
 * Authentication: the Stripe-Signature header (HMAC-SHA256 of "{t}.{raw body}" with the endpoint's signing secret, 5-minute tolerance,
 * constant-time compare). Nothing is read from the body before the signature is valid. Each Stripe event id is stored once; a replay
 * of a processed event is acknowledged without side effects, a failed one is processed again. Live events are ignored while live
 * payments are disabled.
 */
class StripeWebhookController extends Controller
{
    public function receive(Request $request, StripeEventProcessor $processor): JsonResponse
    {
        if (! config('services.stripe.enabled', false)) {
            return response()->json(['ok' => false, 'reason' => 'integration_disabled'], 503);
        }
        $raw = $request->getContent();
        // The body is NOT trusted yet. Its livemode flag only chooses WHICH environment's signing secret the signature is checked
        // against; nothing is acted on unless that secret verifies the signature.
        $peek = json_decode($raw, true);
        $mode = is_array($peek) && ! empty($peek['livemode']) ? 'live' : 'test';
        $secret = StripeEnvironment::webhookSecret($mode);
        if ($secret === '') {
            return response()->json(['ok' => false, 'reason' => 'integration_disabled'], 503);
        }
        if (! StripeApi::verifySignature($raw, (string) $request->header('Stripe-Signature', ''), $secret)) {
            Log::warning('stripe_webhook: rejected (signature or timestamp)', ['ip' => $request->ip(), 'mode' => $mode]);

            return response()->json(['ok' => false, 'reason' => 'unauthorized'], 401);
        }
        $event = json_decode($raw, true);
        if (! is_array($event) || ! is_string($event['id'] ?? null) || ! is_string($event['type'] ?? null)) {
            return response()->json(['ok' => false, 'reason' => 'invalid_payload'], 422);
        }
        $live = $mode === 'live';
        // a correctly signed event proves this environment's endpoint and signing secret (the proof is bound to the secret's fingerprint)
        StripeEnvironment::recordVerification($mode, 'webhook', $secret);
        if ($live && ! StripeEnvironment::liveAllowed()) {
            return response()->json(['ok' => true, 'ignored' => 'live_disabled']);
        }

        $row = StripeEvent::where('event_id', $event['id'])->first();
        if (! $row) {
            try {
                $row = StripeEvent::create(['event_id' => mb_substr($event['id'], 0, 120), 'type' => mb_substr($event['type'], 0, 80), 'livemode' => $live, 'status' => 'received', 'payload' => ['object' => $event['data']['object']['object'] ?? null, 'id' => $event['data']['object']['id'] ?? null], 'received_at' => now()]);
            } catch (UniqueConstraintViolationException) {
                return response()->json(['ok' => true, 'duplicate' => true]);
            }
        } elseif (in_array($row->status, ['processed', 'ignored'], true)) {
            return response()->json(['ok' => true, 'duplicate' => true]);
        }

        try {
            $outcome = $processor->handle($event);
            $row->update(['status' => $outcome === 'ignored' ? 'ignored' : ($outcome === 'failed' ? 'failed' : 'processed'), 'processed_at' => now(), 'attempts' => $row->attempts + 1, 'error' => null]);
        } catch (\Throwable $e) {
            Log::error('stripe_webhook: processing failed', ['event' => $event['id'], 'type' => $event['type'], 'error' => $e->getMessage()]);
            $row->update(['status' => 'failed', 'attempts' => $row->attempts + 1, 'error' => mb_substr($e->getMessage(), 0, 255)]);

            return response()->json(['ok' => false, 'reason' => 'processing_failed'], 500); // Stripe retries
        }

        return response()->json(['ok' => true]);
    }
}
