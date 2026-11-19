<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentGoal extends Model
{
    public const PERIODS = ['daily', 'weekly', 'monthly', 'semester', 'custom'];

    protected $fillable = [
        'user_id', 'title', 'target', 'progress', 'period',
    ];

    protected function casts(): array
    {
        return [
            'target' => 'integer',
            'progress' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
