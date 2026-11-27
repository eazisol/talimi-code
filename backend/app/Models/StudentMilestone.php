<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * A factual learning milestone.
 *
 * Milestones are ONLY created when real progress happens: a goal reaching its target,
 * a student manually logging one, or the system recording an objective event.
 * They are NEVER fabricated or generated from hypothetical data. (CM-B7-11, CM-B7-12)
 */
class StudentMilestone extends Model
{
    protected $fillable = [
        'user_id', 'title', 'achieved_at', 'source_type', 'source_id', 'notes', 'auto_generated',
    ];

    protected function casts(): array
    {
        return [
            'achieved_at' => 'datetime',
            'auto_generated' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }
}
