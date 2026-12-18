<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PeerMessage extends Model
{
    protected $fillable = ['peer_conversation_id', 'sender_id', 'body', 'card_type', 'card_id', 'read_at'];

    protected function casts(): array
    {
        return ['read_at' => 'datetime'];
    }
}
