<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An event the student created in Talimi, optionally mirrored onto Google. */
class CalendarEvent extends Model
{
    protected $fillable = [
        'user_id', 'title', 'description', 'location',
        'starts_at', 'ends_at', 'is_all_day',
        'google_event_id', 'google_synced_at',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'is_all_day' => 'boolean',
            'google_synced_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
