<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LectureTranscriptChunk extends Model
{
    public const PENDING = 'pending';

    public const PROCESSING = 'processing';

    public const DONE = 'done';

    public const SPLIT = 'split';

    public const FAILED = 'failed';

    protected $fillable = [
        'lecture_id', 'parent_id', 'depth', 'start_ms', 'duration_ms', 'overlap_ms', 'status', 'attempts', 'ambiguous_attempts', 'silent', 'speech_seconds', 'submitted_at', 'transcript', 'model',
        'input_tokens', 'output_tokens', 'thought_tokens', 'total_tokens', 'ai_request_id', 'failure_code',
    ];

    protected function casts(): array
    {
        return ['silent' => 'boolean', 'submitted_at' => 'datetime'];
    }

    public function lecture(): BelongsTo
    {
        return $this->belongsTo(Lecture::class);
    }

    public function startSeconds(): float
    {
        return $this->start_ms / 1000;
    }

    public function durationSeconds(): float
    {
        return $this->duration_ms / 1000;
    }
}
