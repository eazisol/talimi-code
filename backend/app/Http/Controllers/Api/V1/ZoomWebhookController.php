<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessZoomWebhookEventJob;
use App\Models\ZoomWebhookEvent;
use App\Services\Zoom\ZoomApi;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Inbound Zoom webhook: POST /api/v1/webhooks/zoom
 *
 * Authentication (Zoom documentation, "Verify webhook events"): Zoom signs `v0:{x-zm-request-timestamp}:{raw body}` with the app's
 * webhook secret token (HMAC-SHA256, hex, prefixed "v0=") in `x-zm-signature`. Every request, INCLUDING the `endpoint.url_validation`
 * challenge, must carry a valid signature and a timestamp inside a 5-minute window; otherwise the endpoint would be an HMAC oracle
 * that signs attacker-chosen text. Valid events are stored once (dedup key), acknowledged with 200 immediately and processed on the
 * queue; duplicates, delayed and out-of-order deliveries are handled by the processor.
 */
class ZoomWebhookController extends Controller
{
    private const WINDOW_SECONDS = 300;

    public function receive(Request $request): JsonResponse
    {
        $secret = (string) config('services.zoom.webhook_secret_token', '');
        if (! config('services.zoom.enabled', false) || $secret === '') {
            return response()->json(['ok' => false, 'reason' => 'integration_disabled'], 503);
        }

        $raw = $request->getContent();
        $timestamp = (string) $request->header('x-zm-request-timestamp', '');
        $signature = (string) $request->header('x-zm-signature', '');
        if (! ctype_digit($timestamp) || abs(time() - (int) $timestamp) > self::WINDOW_SECONDS
            || ! hash_equals(ZoomApi::webhookSignature($secret, $timestamp, $raw), $signature)) {
            Log::warning('zoom_webhook: rejected (signature or timestamp)', ['ip' => $request->ip()]);

            return response()->json(['ok' => false, 'reason' => 'unauthorized'], 401);
        }

        $payload = json_decode($raw, true);
        if (! is_array($payload) || ! is_string($payload['event'] ?? null)) {
            return response()->json(['ok' => false, 'reason' => 'invalid_payload'], 422);
        }
        $event = (string) $payload['event'];

        if ($event === 'endpoint.url_validation') {
            $plain = (string) ($payload['payload']['plainToken'] ?? '');
            if (! preg_match('/^[A-Za-z0-9_\-]{8,128}$/', $plain)) {
                return response()->json(['ok' => false, 'reason' => 'invalid_payload'], 422);
            }

            return response()->json(['plainToken' => $plain, 'encryptedToken' => ZoomApi::validationToken($secret, $plain)]);
        }

        $object = (array) ($payload['payload']['object'] ?? []);
        $participant = (array) ($object['participant'] ?? []);
        $meetingId = isset($object['id']) ? (string) $object['id'] : null;
        $dedup = hash('sha256', implode('|', [
            $event, $payload['event_ts'] ?? '', $object['uuid'] ?? '', $participant['participant_uuid'] ?? ($participant['user_id'] ?? ''), $participant['join_time'] ?? '', $participant['leave_time'] ?? '',
            $payload['payload']['account_id'] ?? '',
        ]));

        try {
            $row = ZoomWebhookEvent::create([
                'dedup_key' => $dedup, 'event' => mb_substr($event, 0, 60), 'event_ts' => is_numeric($payload['event_ts'] ?? null) ? (int) $payload['event_ts'] : null,
                'zoom_meeting_id' => $meetingId ? mb_substr($meetingId, 0, 32) : null, 'zoom_uuid' => isset($object['uuid']) ? mb_substr((string) $object['uuid'], 0, 80) : null,
                'signature_valid' => true, 'status' => 'received', 'payload' => self::sanitize($payload), 'received_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return response()->json(['ok' => true, 'duplicate' => true]); // replay or re-delivery: already stored, never processed twice
        }

        // `meeting.ended` is processed a little later so participant events that Zoom delivers out of order are in by then.
        $job = new ProcessZoomWebhookEventJob($row->id);
        if ($event === 'meeting.ended' && config('queue.default') !== 'sync') {
            $job->delay(now()->addSeconds(45));
        }
        dispatch($job);

        return response()->json(['ok' => true]);
    }

    /** Keeps only what handlers need; recording download tokens and every URL are dropped. */
    private static function sanitize(array $payload): array
    {
        $object = (array) ($payload['payload']['object'] ?? []);
        $files = collect((array) ($object['recording_files'] ?? []))->map(fn ($f) => array_intersect_key((array) $f, array_flip([
            'id', 'recording_type', 'file_type', 'file_extension', 'file_size', 'recording_start', 'recording_end', 'status',
        ])))->values()->all();

        return [
            'event' => $payload['event'] ?? null, 'event_ts' => $payload['event_ts'] ?? null,
            'object' => array_filter([
                'id' => $object['id'] ?? null, 'uuid' => $object['uuid'] ?? null, 'host_id' => $object['host_id'] ?? null, 'topic' => isset($object['topic']) ? mb_substr((string) $object['topic'], 0, 200) : null,
                'start_time' => $object['start_time'] ?? null, 'end_time' => $object['end_time'] ?? null, 'duration' => $object['duration'] ?? null,
                'participant' => isset($object['participant']) ? array_intersect_key((array) $object['participant'], array_flip(['participant_uuid', 'user_id', 'user_name', 'join_time', 'leave_time', 'id'])) : null,
                'recording_files' => $files ?: null, 'recording_count' => $object['recording_count'] ?? null, 'total_size' => $object['total_size'] ?? null,
            ], fn ($v) => $v !== null),
        ];
    }
}
