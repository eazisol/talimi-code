<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\DownloadWhatsAppAttachmentJob;
use App\Models\WhatsAppAttachment;
use App\Models\WhatsAppAuditLog;
use App\Models\WhatsAppGroup;
use App\Models\WhatsAppMessage;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Inbound Green API webhook: POST /api/v1/webhooks/whatsapp
 *
 * AUTHENTICATION (verified against the Green API documentation, 2026-11-27): Green API does NOT sign webhook
 * bodies. It supports a single static token, `webhookUrlToken` (set in the console or with SetSettings), which
 * Green API then sends as `Authorization: Bearer <token>` on every webhook request. That is the only mechanism
 * available, so it is what this endpoint requires (constant-time compare). There is no HMAC and no
 * X-Talimi-Signature header: a real Green API instance could never produce one. Because the token is static, it
 * is only as secret as the TLS channel and the console: rotate it from Admin > Integrations > WhatsApp.
 *
 * Payload (Green API "incomingMessageReceived"): top-level `typeWebhook`, `idMessage`, `timestamp`,
 * `senderData{chatId,sender,senderName}`, `messageData{typeMessage, textMessageData|extendedTextMessageData|
 * fileMessageData{downloadUrl,caption,fileName,mimeType}}`.
 *
 * Unknown / unapproved groups never reach the database. Duplicates are ignored (unique group+message id).
 */
class WhatsAppWebhookController extends Controller
{
    private const SUPPORTED_TYPES = ['incomingMessageReceived'];

    private const MEDIA_TYPES = ['imageMessage', 'documentMessage', 'audioMessage', 'videoMessage'];

    public function receive(Request $request): JsonResponse
    {
        if (! config('services.whatsapp.enabled', false)) {
            return response()->json(['ok' => false, 'reason' => 'integration_disabled'], 503);
        }

        if (! $this->tokenIsValid($request)) {
            Log::warning('whatsapp_webhook: invalid or missing bearer token', ['ip' => $request->ip()]);
            WhatsAppAuditLog::record('webhook_bad_token', null, null, null, 'Request rejected: bearer token mismatch');

            return response()->json(['ok' => false, 'reason' => 'unauthorized'], 401);
        }

        $payload = $request->json()->all();
        $type = $payload['typeWebhook'] ?? ($payload['typeNotification'] ?? null);
        if (! in_array($type, self::SUPPORTED_TYPES, true)) {
            return response()->json(['ok' => true]); // Green API sends many event types: acknowledge and ignore
        }

        $messageData = (array) ($payload['messageData'] ?? []);
        $senderData = (array) ($payload['senderData'] ?? []);
        $chatId = $senderData['chatId'] ?? null;
        $messageId = $payload['idMessage'] ?? null;
        if (! is_string($chatId) || ! is_string($messageId) || $chatId === '' || $messageId === '') {
            return response()->json(['ok' => false, 'reason' => 'missing_fields'], 422);
        }

        $group = WhatsAppGroup::where('chat_id', $chatId)->where('admin_approved', true)->where('active', true)->first();
        if (! $group) {
            WhatsAppAuditLog::record('webhook_rejected_unknown_group', null, null, null, "Rejected chatId={$chatId}: not approved", ['chat_id' => $chatId]);

            return response()->json(['ok' => false, 'reason' => 'group_not_approved']); // 200: stop Green API retries
        }

        if (WhatsAppMessage::where('whatsapp_group_id', $group->id)->where('green_api_message_id', $messageId)->exists()) {
            return response()->json(['ok' => true, 'duplicate' => true]);
        }

        $msgType = (string) ($messageData['typeMessage'] ?? 'unknown');
        $file = (array) ($messageData['fileMessageData'] ?? []);
        $body = $messageData['textMessageData']['textMessage']
            ?? $messageData['extendedTextMessageData']['text']
            ?? ($file['caption'] ?? null);
        $sentTs = $payload['timestamp'] ?? null;
        $sentAt = is_numeric($sentTs) ? Carbon::createFromTimestamp((int) $sentTs) : now();

        $message = WhatsAppMessage::create([
            'whatsapp_group_id' => $group->id,
            'green_api_message_id' => $messageId,
            'sender_jid' => $senderData['sender'] ?? null,
            'body' => is_string($body) ? mb_substr($body, 0, 20000) : null,
            'type' => mb_substr($msgType, 0, 32),
            'sent_at' => $sentAt,
            'raw_payload' => $this->minimalPayload($payload), // no sender name/phone beyond the JID, never shown to students
        ]);
        $group->forceFill(['last_message_at' => $sentAt])->save();

        if (in_array($msgType, self::MEDIA_TYPES, true) && ! empty($file['downloadUrl'])) {
            $attachment = WhatsAppAttachment::create([
                'whatsapp_message_id' => $message->id,
                'green_api_url' => mb_substr((string) $file['downloadUrl'], 0, 2000),
                'mime_type' => isset($file['mimeType']) ? mb_substr((string) $file['mimeType'], 0, 128) : null,
                'filename' => isset($file['fileName']) ? mb_substr(basename((string) $file['fileName']), 0, 200) : null,
                'download_status' => 'pending',
            ]);
            DownloadWhatsAppAttachmentJob::dispatch($attachment->id);
        }

        WhatsAppAuditLog::record('webhook_received', $group->id, $message->id, null, "Ingested type={$msgType}");

        return response()->json(['ok' => true, 'message_id' => $message->id]);
    }

    /** Static bearer token check. With no token configured only local/testing accepts requests. */
    private function tokenIsValid(Request $request): bool
    {
        $secret = (string) config('services.whatsapp.webhook_secret', '');
        if ($secret === '') {
            return in_array(config('app.env'), ['local', 'testing'], true);
        }
        $header = (string) $request->header('Authorization', '');
        if (! str_starts_with($header, 'Bearer ')) {
            return false;
        }

        return hash_equals($secret, substr($header, 7));
    }

    /** @return array<string, mixed> */
    private function minimalPayload(array $payload): array
    {
        return [
            'typeWebhook' => $payload['typeWebhook'] ?? null,
            'idMessage' => $payload['idMessage'] ?? null,
            'timestamp' => $payload['timestamp'] ?? null,
            'typeMessage' => $payload['messageData']['typeMessage'] ?? null,
        ];
    }
}
