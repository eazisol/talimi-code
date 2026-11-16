<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class MentorSession extends Model
{
    protected $table = 'mentor_sessions';

    protected $fillable = [
        'mentor_profile_id', 'mentor_id', 'student_id', 'type', 'status',
        'scheduled_at', 'duration_minutes', 'timezone', 'topic', 'note',
        'meeting_url', 'price_cents', 'payment_status', 'cancel_reason',
        'completed_at', 'cancelled_at',
    ];

    /** Accepting a session used to store this made-up lookup URL, which is not a real meeting. */
    private const LEGACY_PLACEHOLDER_URL = 'https://meet.google.com/lookup/talimi-';

    /**
     * The meeting link, or null while the provider has not given a real one. Rows saved with the old
     * placeholder read as "no link yet" everywhere (API, calendar, sharing) without touching the data.
     */
    protected function meetingUrl(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => $value !== null && str_starts_with($value, self::LEGACY_PLACEHOLDER_URL)
                ? null
                : $value,
        );
    }

    protected static function booted(): void
    {
        // A slot is only held while the booking is live; see the slot_lock migration.
        static::saving(function (MentorSession $session) {
            $live = in_array($session->status, ['pending', 'upcoming'], true) && $session->scheduled_at;
            $session->slot_lock = $live
                ? $session->scheduled_at->copy()->utc()->format('Y-m-d H:i:s')
                : null;
        });
    }

    protected function casts(): array
    {
        return [
            'scheduled_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'duration_minutes' => 'integer',
            'price_cents' => 'integer',
        ];
    }

    public function mentorProfile(): BelongsTo
    {
        return $this->belongsTo(MentorProfile::class);
    }

    public function mentor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'mentor_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    public function review(): HasOne
    {
        return $this->hasOne(SessionReview::class);
    }
}
