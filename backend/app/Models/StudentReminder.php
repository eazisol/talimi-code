<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class StudentReminder extends Model
{
    public const CHANNEL_IN_APP = 'in_app';

    public const CHANNELS = [self::CHANNEL_IN_APP];

    protected $fillable = [
        'user_id', 'title', 'description', 'remind_at', 'channel',
        'related_type', 'related_id', 'sent_at', 'calendar_event_id',
    ];

    protected function casts(): array
    {
        return [
            'remind_at' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function related(): MorphTo
    {
        return $this->morphTo();
    }

    public function isDue(): bool
    {
        return $this->sent_at === null && $this->remind_at !== null && $this->remind_at->lte(now());
    }
}
