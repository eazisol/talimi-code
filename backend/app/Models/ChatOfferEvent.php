<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Append-only audit trail of one chat offer. */
class ChatOfferEvent extends Model
{
    public $timestamps = false;

    protected $fillable = ['chat_offer_id', 'actor_id', 'action', 'from_status', 'to_status', 'meta', 'created_at'];

    protected function casts(): array
    {
        return ['meta' => 'array', 'created_at' => 'datetime'];
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(ChatOffer::class, 'chat_offer_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
