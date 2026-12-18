<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A participant of an approved WhatsApp group as Green API reports it (phone digits only; never shown in full to anyone). */
class WhatsAppGroupParticipant extends Model
{
    protected $table = 'whatsapp_group_participants';

    protected $fillable = ['whatsapp_group_id', 'jid', 'phone', 'is_admin', 'last_seen_at'];

    protected $casts = ['is_admin' => 'boolean', 'last_seen_at' => 'datetime'];

    public function group(): BelongsTo
    {
        return $this->belongsTo(WhatsAppGroup::class, 'whatsapp_group_id');
    }
}
