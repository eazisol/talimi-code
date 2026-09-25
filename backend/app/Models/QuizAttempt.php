<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QuizAttempt extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $fillable = ['quiz_id', 'user_id', 'score', 'total_questions', 'answers', 'completed_at'];

    protected function casts(): array
    {
        return [
            'score' => 'integer',
            'total_questions' => 'integer',
            'answers' => 'array',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * `score` holds the number of correct answers, so the percentage is derived
     * from the question count captured when the attempt was submitted.
     */
    public function percentage(): int
    {
        if ($this->total_questions < 1) {
            return 0;
        }

        return (int) round(($this->score / $this->total_questions) * 100);
    }

    public function quiz(): BelongsTo
    {
        return $this->belongsTo(Quiz::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
