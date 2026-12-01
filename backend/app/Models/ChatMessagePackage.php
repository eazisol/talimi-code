<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChatMessagePackage extends Model
{
    public const PENDING_PAYMENT = 'pending_payment';

    public const ACTIVE = 'active';

    public const EXHAUSTED = 'exhausted';

    public const CANCELLED = 'cancelled';

    protected $fillable = ['chat_offer_id', 'conversation_id', 'student_id', 'provider_id', 'total_messages', 'used_messages', 'status', 'payment_reference', 'activated_at'];

    protected function casts(): array
    {
        return ['total_messages' => 'integer', 'used_messages' => 'integer', 'activated_at' => 'datetime'];
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(ChatOffer::class, 'chat_offer_id');
    }

    public function remaining(): int
    {
        return max(0, $this->total_messages - $this->used_messages);
    }
}
