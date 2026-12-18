<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PeerConversation extends Model
{
    protected $fillable = ['initiator_id', 'recipient_id', 'status', 'recipient_anonymous', 'identity_revealed_at', 'source_type', 'source_id', 'last_message_at'];

    protected function casts(): array
    {
        return ['recipient_anonymous' => 'boolean', 'identity_revealed_at' => 'datetime', 'last_message_at' => 'datetime'];
    }

    public function messages(): HasMany
    {
        return $this->hasMany(PeerMessage::class);
    }

    public function includes(int $userId): bool
    {
        return $this->initiator_id === $userId || $this->recipient_id === $userId;
    }

    public function otherId(int $userId): int
    {
        return $this->initiator_id === $userId ? $this->recipient_id : $this->initiator_id;
    }

    /** True when `$viewerId` must NOT learn who the other side is (the anonymous author's identity). */
    public function hidesOtherFrom(int $viewerId): bool
    {
        return $this->recipient_anonymous && $this->identity_revealed_at === null && $viewerId === $this->initiator_id;
    }
}
