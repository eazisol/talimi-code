<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Flashcard extends Model
{
    use HasFactory;

    protected $fillable = [
        'deck_id', 'front', 'back', 'source_summary_id',
        'repetitions', 'interval_days', 'ease_factor', 'due_at', 'last_reviewed_at', 'lapses',
    ];

    protected function casts(): array
    {
        return [
            'due_at' => 'datetime',
            'last_reviewed_at' => 'datetime',
            'repetitions' => 'integer',
            'interval_days' => 'integer',
            'lapses' => 'integer',
            'ease_factor' => 'float',
        ];
    }

    public function deck(): BelongsTo
    {
        return $this->belongsTo(FlashcardDeck::class, 'deck_id');
    }

    public function sourceSummary(): BelongsTo
    {
        return $this->belongsTo(Summary::class, 'source_summary_id');
    }
}
