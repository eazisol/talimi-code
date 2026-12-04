<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ZoomWebhookEvent extends Model
{
    public $timestamps = false;

    protected $fillable = ['dedup_key', 'event', 'event_ts', 'zoom_meeting_id', 'zoom_uuid', 'signature_valid', 'status', 'attempts', 'error', 'payload', 'received_at', 'processed_at'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'signature_valid' => 'boolean', 'received_at' => 'datetime', 'processed_at' => 'datetime'];
    }
}
