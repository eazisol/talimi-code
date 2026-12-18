<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ZoomRecording extends Model
{
    protected $fillable = ['zoom_meeting_id', 'zoom_file_id', 'recording_type', 'file_type', 'file_size', 'recorded_at', 'status'];

    protected function casts(): array
    {
        return ['recorded_at' => 'datetime', 'file_size' => 'integer'];
    }

    public function meeting(): BelongsTo
    {
        return $this->belongsTo(ZoomMeeting::class, 'zoom_meeting_id');
    }

    /** Video or audio the browser can play; transcripts and chat logs are text. */
    public function isMedia(): bool
    {
        return in_array(strtoupper((string) $this->file_type), ['MP4', 'M4A'], true);
    }
}
