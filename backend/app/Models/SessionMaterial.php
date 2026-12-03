<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SessionMaterial extends Model
{
    protected $fillable = ['mentor_session_id', 'kind', 'summary_text', 'recording_url', 'source', 'consent_confirmed', 'shared_at', 'revoked_at'];

    protected function casts(): array
    {
        return ['consent_confirmed' => 'boolean', 'shared_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(MentorSession::class, 'mentor_session_id');
    }

    public function isShared(): bool
    {
        return $this->shared_at !== null && $this->revoked_at === null;
    }
}
