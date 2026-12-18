<?php

namespace App\Jobs;

use App\Integrations\Security\Redactor;
use App\Models\WhatsAppAttachment;
use App\Models\WhatsAppAuditLog;
use App\Services\GreenApiClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Downloads one WhatsApp media file into PRIVATE storage. The job carries only the attachment id (never a URL or
 * a credential). The type is read from the bytes, not from the sender's claim; only a short allowlist is kept; the
 * Green API URL is dropped after a successful download because it is time-limited and may embed access data.
 */
class DownloadWhatsAppAttachmentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 60;

    public int $timeout = 120;

    /** mime => extension */
    public const ALLOWED = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif',
        'application/pdf' => 'pdf', 'text/plain' => 'txt',
        'application/msword' => 'doc', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-powerpoint' => 'ppt', 'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
        'application/vnd.ms-excel' => 'xls', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'audio/mpeg' => 'mp3', 'audio/ogg' => 'ogg', 'audio/mp4' => 'm4a', 'audio/x-wav' => 'wav', 'audio/wav' => 'wav',
        'video/mp4' => 'mp4',
    ];

    public function __construct(public readonly int $attachmentId)
    {
    }

    public function handle(GreenApiClient $client): void
    {
        $attachment = WhatsAppAttachment::with('message.group')->find($this->attachmentId);
        if (! $attachment || $attachment->download_status === 'downloaded') {
            return;
        }
        $group = $attachment->message?->group;
        if (! $group || ! $group->acceptsMessages() || ! config('services.whatsapp.enabled')) {
            return;
        }
        if (! $attachment->green_api_url) {
            $this->fail422($attachment, 'no_url', 'Green API sent no download address.');

            return;
        }

        try {
            $bytes = $client->fetchMedia($attachment->green_api_url);
        } catch (\Throwable $e) {
            $attachment->update(['download_status' => 'failed', 'download_error' => Redactor::clean($e->getMessage(), [], 300)]);
            WhatsAppAuditLog::record('attachment_failed', $group->id, $attachment->whatsapp_message_id, null, 'Attachment download failed');
            if ($this->attempts() < $this->tries) {
                throw $e; // let the queue retry
            }

            return;
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: '';
        if (! isset(self::ALLOWED[$mime])) {
            $this->fail422($attachment, 'type_not_allowed', 'This file type is not allowed.');

            return;
        }

        $path = 'whatsapp/'.$group->id.'/'.Str::uuid().'.'.self::ALLOWED[$mime];
        Storage::disk('private')->put($path, $bytes);
        $attachment->update([
            'storage_path' => $path, 'mime_type' => $mime, 'file_size_bytes' => strlen($bytes),
            'download_status' => 'downloaded', 'downloaded_at' => now(), 'download_error' => null,
            'green_api_url' => null,
        ]);
        WhatsAppAuditLog::record('attachment_downloaded', $group->id, $attachment->whatsapp_message_id, null, "Stored {$mime}");
    }

    private function fail422(WhatsAppAttachment $attachment, string $code, string $message): void
    {
        $attachment->update(['download_status' => 'failed', 'download_error' => $message]);
        WhatsAppAuditLog::record('attachment_rejected', $attachment->message?->whatsapp_group_id, $attachment->whatsapp_message_id, null, $code);
    }
}
