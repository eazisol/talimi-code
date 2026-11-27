<?php

namespace App\Jobs;

use App\Models\WhatsAppAttachment;
use App\Models\WhatsAppAuditLog;
use App\Models\WhatsAppGroup;
use App\Models\WhatsAppMessage;
use App\Services\GreenApiClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Batch 9 / CM-B9 — sync messages for a WhatsApp group via Green API.
 *
 * Triggered by the webhook handler after a new message arrives, or manually
 * by an admin. Fetches the capped history window from Green API
 * (getChatHistory, up to 1 000 messages), deduplicates against
 * whatsapp_messages, and queues attachment downloads.
 *
 * IMPORTANT: Green API caps at 1 000 messages per getChatHistory call.
 * Pre-integration history is NOT available. Never promise full archive.
 *
 * Duplicate prevention:
 *   - Database unique index on (whatsapp_group_id, green_api_message_id)
 *   - Job itself skips already-known message IDs before any DB write
 */
class SyncWhatsAppMessagesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 3;
    public int $backoff = 60;
    public int $timeout = 120;

    public function __construct(public readonly int $groupId) {}

    public function handle(GreenApiClient $greenApi): void
    {
        if (! config('services.whatsapp.enabled', false)) {
            Log::info('SyncWhatsAppMessagesJob: integration disabled, skipping', [
                'group_id' => $this->groupId,
            ]);

            return;
        }

        if (! $greenApi->hasCredentials()) {
            Log::warning('SyncWhatsAppMessagesJob: no credentials — live sync blocked', [
                'group_id' => $this->groupId,
                'docs'     => 'docs/requirements/GREEN_API_SETUP.md',
            ]);

            return;
        }

        $group = WhatsAppGroup::find($this->groupId);

        if (! $group || ! $group->acceptsMessages()) {
            Log::info('SyncWhatsAppMessagesJob: group not found or not approved', [
                'group_id' => $this->groupId,
            ]);

            return;
        }

        // ── Fetch history from Green API ──────────────────────────────────────
        try {
            $messages = $greenApi->getChatHistory($group->chat_id, 100);
        } catch (\Throwable $e) {
            $group->forceFill(['last_sync_at' => now(), 'last_sync_error' => \App\Integrations\Security\Redactor::clean($e->getMessage(), [], 300)])->save();
            throw $e;
        }

        $newCount = 0;

        foreach ($messages as $raw) {
            $messageId = $raw['idMessage'] ?? null;
            if (! $messageId) {
                continue;
            }

            // Duplicate prevention
            if (WhatsAppMessage::where('whatsapp_group_id', $group->id)
                ->where('green_api_message_id', $messageId)
                ->exists()) {
                continue;
            }

            $sentTs = $raw['timestamp'] ?? null;
            $sentAt = $sentTs ? \Carbon\Carbon::createFromTimestamp((int) $sentTs) : now();

            $body = $raw['textMessage']
                ?? $raw['extendedTextMessageData']['text']
                ?? null;

            $msgType = $raw['typeMessage'] ?? 'unknown';

            DB::transaction(function () use ($group, $raw, $messageId, $sentAt, $body, $msgType, &$newCount) {
                $message = WhatsAppMessage::create([
                    'whatsapp_group_id'    => $group->id,
                    'green_api_message_id' => $messageId,
                    'sender_jid'           => $raw['senderId'] ?? null,
                    'body'                 => $body,
                    'type'                 => $msgType,
                    'sent_at'              => $sentAt,
                    'raw_payload'          => ['idMessage' => $messageId, 'timestamp' => $raw['timestamp'] ?? null, 'typeMessage' => $msgType],
                ]);

                // Queue attachment download for media messages
                if (in_array($msgType, ['imageMessage', 'documentMessage', 'audioMessage', 'videoMessage'], true)) {
                    $attachment = WhatsAppAttachment::create([
                        'whatsapp_message_id' => $message->id,
                        'green_api_url'       => isset($raw['downloadUrl']) ? mb_substr((string) $raw['downloadUrl'], 0, 2000) : null,
                        'mime_type'           => isset($raw['mimeType']) ? mb_substr((string) $raw['mimeType'], 0, 128) : null,
                        'filename'            => isset($raw['fileName']) ? mb_substr(basename((string) $raw['fileName']), 0, 200) : null,
                        'download_status'     => 'pending',
                    ]);
                    \App\Jobs\DownloadWhatsAppAttachmentJob::dispatch($attachment->id);
                }

                $newCount++;
            });
        }

        $group->forceFill(['last_sync_at' => now(), 'last_sync_error' => null])->save();

        WhatsAppAuditLog::record(
            'group_synced',
            $group->id, null, null,
            "SyncJob: {$newCount} new messages from getChatHistory(100)",
            ['group_chat_id' => $group->chat_id, 'new_count' => $newCount]
        );

        Log::info('SyncWhatsAppMessagesJob: complete', [
            'group_id'  => $group->id,
            'new_count' => $newCount,
        ]);
    }

    public function failed(\Throwable $e): void
    {
        Log::error('SyncWhatsAppMessagesJob: failed', [
            'group_id' => $this->groupId,
            'error'    => \App\Integrations\Security\Redactor::clean($e->getMessage(), [], 300),
        ]);
    }
}
