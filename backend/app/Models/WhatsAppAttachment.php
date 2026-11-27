<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Batch 9 / CM-B9 — file attachment belonging to a WhatsApp message.
 *
 * download_status: pending | downloaded | failed
 *
 * @property int    $id
 * @property int    $whatsapp_message_id
 * @property string|null $green_api_url
 * @property string|null $mime_type
 * @property string|null $filename
 * @property int|null    $file_size_bytes
 * @property string|null $storage_path
 * @property string      $download_status
 */
class WhatsAppAttachment extends Model
{
    use HasFactory;

    protected $table = 'whatsapp_attachments';

    protected $fillable = [
        'whatsapp_message_id',
        'green_api_url',
        'mime_type',
        'filename',
        'file_size_bytes',
        'storage_path',
        'download_status',
        'downloaded_at',
        'download_error',
    ];

    protected $casts = [
        'downloaded_at'   => 'datetime',
        'file_size_bytes' => 'integer',
    ];

    public function message(): BelongsTo
    {
        return $this->belongsTo(WhatsAppMessage::class, 'whatsapp_message_id');
    }
}
