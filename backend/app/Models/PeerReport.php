<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PeerReport extends Model
{
    protected $fillable = ['peer_conversation_id', 'reporter_id', 'reason', 'status'];
}
