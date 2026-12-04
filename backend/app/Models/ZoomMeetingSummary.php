<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ZoomMeetingSummary extends Model
{
    protected $fillable = ['zoom_meeting_id', 'status', 'stage', 'summary_text', 'edited', 'error_code', 'attempts', 'generated_at', 'shared_at', 'revoked_at'];

    protected $hidden = ['summary_text'];

    protected function casts(): array
    {
        return ['summary_text' => 'encrypted', 'edited' => 'boolean', 'generated_at' => 'datetime', 'shared_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    public function meeting(): BelongsTo
    {
        return $this->belongsTo(ZoomMeeting::class, 'zoom_meeting_id');
    }

    public function isShared(): bool
    {
        return $this->shared_at !== null && $this->revoked_at === null;
    }
}
