<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SessionReview extends Model
{
    protected $fillable = [
        'mentor_session_id', 'zoom_meeting_id', 'mentor_profile_id', 'student_id', 'rating', 'recommend', 'comment', 'tags', 'status', 'admin_reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'tags' => 'array',
            'rating' => 'integer',
            'recommend' => 'boolean',
            'admin_reviewed_at' => 'datetime',
        ];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(MentorSession::class, 'mentor_session_id');
    }

    public function mentorProfile(): BelongsTo
    {
        return $this->belongsTo(MentorProfile::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_id');
    }
}
