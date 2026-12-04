<?php

namespace App\Http\Resources;

use App\Models\ZoomMeeting;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a chat may show about a meeting. Deliberately free of the join link, the host link, the Zoom meeting id, the host account and
 * viewer-specific flags (the same payload is broadcast to both participants; the browser derives "Start" from provider_id).
 *
 * @mixin ZoomMeeting
 */
class ZoomMeetingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var ZoomMeeting $m */
        $m = $this->resource;

        return [
            'id' => $m->public_id,
            'conversation_id' => $m->conversation_id,
            'session_id' => $m->mentor_session_id,
            'kind' => $m->kind,
            'status' => $m->displayStatus(),
            'topic' => $m->topic,
            'scheduled_at' => $m->scheduled_at?->toIso8601String(),
            'ends_at' => $m->endsAt()?->toIso8601String(),
            'join_opens_at' => $m->scheduled_at?->copy()->subMinutes(ZoomMeeting::EARLY_JOIN_MINUTES)->toIso8601String(),
            'duration_minutes' => $m->duration_minutes,
            'timezone' => $m->timezone,
            'provider_id' => $m->provider_id,
            'student_id' => $m->student_id,
            'provider_name' => $m->relationLoaded('provider') ? $m->provider?->name : null,
            'student_name' => $m->relationLoaded('student') ? $m->student?->name : null,
            'started_at' => $m->started_at?->toIso8601String(),
            'ended_at' => $m->ended_at?->toIso8601String(),
            'cancel_reason' => $m->cancel_reason,
            'failed' => $m->status === 'failed',
        ];
    }
}
