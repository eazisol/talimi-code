<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ZoomMeetingEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['zoom_meeting_id', 'actor_id', 'type', 'meta'];

    protected function casts(): array
    {
        return ['meta' => 'array'];
    }
}
