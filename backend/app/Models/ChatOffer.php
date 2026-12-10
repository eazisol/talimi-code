<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A provider's structured offer inside a conversation: a booking offer (real slots) or a payment request.
 * Never marked paid: a payment offer can only reach "accepted" (the student agrees) until a verified payment provider exists.
 */
class ChatOffer extends Model
{
    public const KIND_BOOKING = 'booking';

    public const KIND_PAYMENT = 'payment';

    public const PENDING = 'pending';

    public const ACCEPTED = 'accepted';

    public const DECLINED = 'declined';

    public const CANCELLED = 'cancelled';

    public const EXPIRED = 'expired';

    protected $fillable = [
        'conversation_id', 'created_by', 'recipient_id', 'kind', 'status', 'title', 'description', 'session_type', 'duration_minutes',
        'price_cents', 'message_quantity', 'currency', 'slots', 'timezone', 'selected_slot', 'session_id', 'expires_at', 'responded_at', 'idempotency_key', 'pricing_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'slots' => 'array',
            'expires_at' => 'datetime',
            'responded_at' => 'datetime',
            'price_cents' => 'integer',
            'duration_minutes' => 'integer',
            'message_quantity' => 'integer',
            'pricing_snapshot' => 'array',
        ];
    }

    public function package(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(ChatMessagePackage::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_id');
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(MentorSession::class, 'session_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(ChatOfferEvent::class)->orderBy('id');
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }
}
