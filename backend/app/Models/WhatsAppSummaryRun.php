<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsAppSummaryRun extends Model
{
    protected $table = 'whatsapp_summary_runs';

    protected $fillable = ['user_id', 'whatsapp_group_id', 'from_date', 'to_date', 'status', 'message_count', 'lecture_id', 'summary_id', 'error_code', 'error_message', 'attempts'];

    protected $casts = ['from_date' => 'date:Y-m-d', 'to_date' => 'date:Y-m-d'];

    public function group(): BelongsTo
    {
        return $this->belongsTo(WhatsAppGroup::class, 'whatsapp_group_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function lecture(): BelongsTo
    {
        return $this->belongsTo(Lecture::class);
    }

    public function isActive(): bool
    {
        return in_array($this->status, ['queued', 'processing'], true);
    }
}
