<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StripeEvent extends Model
{
    public $timestamps = false;

    protected $fillable = ['event_id', 'type', 'livemode', 'status', 'attempts', 'error', 'payload', 'received_at', 'processed_at'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'livemode' => 'boolean', 'received_at' => 'datetime', 'processed_at' => 'datetime'];
    }
}
