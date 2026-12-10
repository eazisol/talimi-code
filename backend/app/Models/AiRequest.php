<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiRequest extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $fillable = [
        'lecture_id', 'user_id', 'provider', 'model', 'feature', 'tokens_used', 'input_tokens', 'output_tokens', 'thought_tokens', 'audio_seconds', 'duration_ms',
        'status', 'attempt', 'cost_micros', 'cost_currency', 'cost_status', 'rate_id', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'tokens_used' => 'integer',
            'duration_ms' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function lecture(): BelongsTo
    {
        return $this->belongsTo(Lecture::class);
    }
}
