<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A participant the automatic phone matching could not decide on: an administrator resolves it by hand. */
class WhatsAppMatchReview extends Model
{
    protected $table = 'whatsapp_match_reviews';

    protected $fillable = ['whatsapp_group_id', 'participant_id', 'reason', 'candidate_user_ids', 'status', 'resolved_by', 'resolved_at'];

    protected $casts = ['candidate_user_ids' => 'array', 'resolved_at' => 'datetime'];

    public function group(): BelongsTo
    {
        return $this->belongsTo(WhatsAppGroup::class, 'whatsapp_group_id');
    }

    public function participant(): BelongsTo
    {
        return $this->belongsTo(WhatsAppGroupParticipant::class, 'participant_id');
    }
}
