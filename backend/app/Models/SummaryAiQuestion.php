<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One question asked about a summary through "Ask AI", with its answer. */
class SummaryAiQuestion extends Model
{
    protected $fillable = ['user_id', 'summary_id', 'question', 'selection', 'answer', 'thread_id', 'action', 'proposal'];

    /** @var array<string, string> */
    protected $casts = ['proposal' => 'array'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function summary(): BelongsTo
    {
        return $this->belongsTo(Summary::class);
    }
}
