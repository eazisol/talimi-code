<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A student's exam or test.
 * Used for linking reminders (CM-B7-10) and the progress panel (CM-B7-11).
 */
class StudentExam extends Model
{
    public const STATUSES = ['upcoming', 'completed', 'cancelled'];

    protected $fillable = [
        'user_id', 'title', 'description', 'exam_at', 'course_id', 'status', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'exam_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }
}
