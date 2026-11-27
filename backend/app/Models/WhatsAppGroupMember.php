<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An admin-authorized student for one approved WhatsApp group. The only source of student access. */
class WhatsAppGroupMember extends Model
{
    protected $table = 'whatsapp_group_members';

    protected $fillable = ['whatsapp_group_id', 'user_id', 'status', 'source', 'matched_jid', 'added_by', 'revoked_by', 'revoked_at'];

    protected $casts = ['revoked_at' => 'datetime'];

    public function group(): BelongsTo
    {
        return $this->belongsTo(WhatsAppGroup::class, 'whatsapp_group_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
