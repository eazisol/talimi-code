<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CalendarEventLink extends Model
{
    protected $fillable = [
        'mentor_session_id', 'user_id', 'google_calendar_id', 'google_event_id', 'synced_at',
    ];

    protected function casts(): array
    {
        return ['synced_at' => 'datetime'];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(MentorSession::class, 'mentor_session_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
