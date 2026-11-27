<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Batch 9 / CM-B9 — append-only audit log for WhatsApp integration events.
 *
 * Never update or delete rows in this table.
 *
 * @property int    $id
 * @property string $action
 * @property int|null $whatsapp_group_id
 * @property int|null $whatsapp_message_id
 * @property int|null $actor_id
 * @property string|null $detail
 * @property array|null  $context
 * @property \Illuminate\Support\Carbon $created_at
 */
class WhatsAppAuditLog extends Model
{
    // No updated_at — this table is append-only
    public const UPDATED_AT = null;

    protected $table = 'whatsapp_audit_log';

    protected $fillable = [
        'action',
        'whatsapp_group_id',
        'whatsapp_message_id',
        'actor_id',
        'detail',
        'context',
    ];

    protected $casts = [
        'context'    => 'array',
        'created_at' => 'datetime',
    ];

    // -------------------------------------------------------------------------
    // Factory helper
    // -------------------------------------------------------------------------

    /**
     * Append one audit entry without throwing — log errors to Laravel's logger instead.
     */
    public static function record(
        string $action,
        ?int $groupId = null,
        ?int $messageId = null,
        ?int $actorId = null,
        ?string $detail = null,
        array $context = []
    ): void {
        try {
            static::create([
                'action'               => $action,
                'whatsapp_group_id'    => $groupId,
                'whatsapp_message_id'  => $messageId,
                'actor_id'             => $actorId,
                'detail'               => $detail,
                'context'              => $context ?: null,
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('whatsapp_audit_log write failed', [
                'action' => $action,
                'error'  => $e->getMessage(),
            ]);
        }
    }

    // -------------------------------------------------------------------------
    // Relations
    // -------------------------------------------------------------------------

    public function group(): BelongsTo
    {
        return $this->belongsTo(WhatsAppGroup::class, 'whatsapp_group_id');
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(WhatsAppMessage::class, 'whatsapp_message_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
