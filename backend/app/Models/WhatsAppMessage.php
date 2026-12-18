<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Batch 9 / CM-B9 — a single message ingested from an approved WhatsApp group.
 *
 * Idempotency key: (whatsapp_group_id, green_api_message_id).
 *
 * @property int    $id
 * @property int    $whatsapp_group_id
 * @property string $green_api_message_id
 * @property string|null $sender_jid
 * @property string|null $body
 * @property string $type
 * @property \Illuminate\Support\Carbon|null $sent_at
 */
class WhatsAppMessage extends Model
{
    use HasFactory;

    protected $table = 'whatsapp_messages';

    protected $fillable = [
        'whatsapp_group_id',
        'green_api_message_id',
        'sender_jid',
        'body',
        'type',
        'sent_at',
        'summary_id',
        'raw_payload',
    ];

    protected $casts = [
        'sent_at'     => 'datetime',
        'raw_payload' => 'array',
    ];

    // -------------------------------------------------------------------------
    // Relations
    // -------------------------------------------------------------------------

    public function group(): BelongsTo
    {
        return $this->belongsTo(WhatsAppGroup::class, 'whatsapp_group_id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(WhatsAppAttachment::class, 'whatsapp_message_id');
    }

    public function summary(): BelongsTo
    {
        return $this->belongsTo(Summary::class, 'summary_id');
    }
}
