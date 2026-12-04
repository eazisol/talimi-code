<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A Zoom meeting started from a chat. `join_url` is encrypted; the host start URL is never stored. */
class ZoomMeeting extends Model
{
    public const LIVE = ['scheduled', 'ready', 'in_progress'];
    public const EARLY_JOIN_MINUTES = 15;

    protected $fillable = [
        'public_id', 'conversation_id', 'mentor_session_id', 'provider_id', 'student_id', 'created_by', 'kind', 'status', 'topic',
        'scheduled_at', 'duration_minutes', 'timezone', 'host_email', 'zoom_meeting_id', 'zoom_uuid', 'zoom_host_id', 'join_url',
        'idempotency_key', 'failure_reason', 'cancel_reason', 'started_at', 'ended_at', 'cancelled_at',
        'rating_prompted_at', 'rating_reminded_at', 'recording_consent', 'recording_requested_at', 'recording_consent_at', 'recording_status', 'recording_shared_at', 'recording_revoked_at', 'recording_external_share',
    ];

    protected $hidden = ['join_url', 'zoom_host_id', 'host_email'];

    protected function casts(): array
    {
        return [
            'scheduled_at' => 'datetime', 'started_at' => 'datetime', 'ended_at' => 'datetime', 'cancelled_at' => 'datetime',
            'duration_minutes' => 'integer', 'join_url' => 'encrypted',
            'rating_prompted_at' => 'datetime', 'rating_reminded_at' => 'datetime', 'recording_requested_at' => 'datetime', 'recording_consent_at' => 'datetime', 'recording_shared_at' => 'datetime', 'recording_revoked_at' => 'datetime', 'recording_external_share' => 'boolean',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(MentorSession::class, 'mentor_session_id');
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'provider_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    public function includes(int $userId): bool
    {
        return $this->provider_id === $userId || $this->student_id === $userId;
    }

    public function endsAt(): ?\Carbon\CarbonInterface
    {
        return $this->scheduled_at?->copy()->addMinutes($this->duration_minutes);
    }

    /** The state shown to people. "ready" is derived (the join window opened) so no scheduler is needed. */
    public function displayStatus(): string
    {
        if ($this->status === 'scheduled' && $this->zoom_meeting_id && $this->scheduled_at
            && now()->greaterThanOrEqualTo($this->scheduled_at->copy()->subMinutes(self::EARLY_JOIN_MINUTES))) {
            return 'ready';
        }

        return $this->status;
    }

    public function recordings(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ZoomRecording::class);
    }

    public function recordingShared(): bool
    {
        return $this->recording_shared_at !== null && $this->recording_revoked_at === null;
    }

    /** Provider: always (their own meeting). Student: only a recording the provider shared, with the student's consent, not revoked. */
    public function recordingVisibleTo(int $userId): bool
    {
        if ($this->provider_id === $userId) {
            return $this->recording_status === 'available';
        }

        return $this->student_id === $userId && $this->recording_status === 'available' && $this->recording_consent === 'granted' && $this->recordingShared();
    }

    public function isLive(): bool
    {
        return in_array($this->status, self::LIVE, true);
    }
}
