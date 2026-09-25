<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ConversationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $userId = $request->user()?->id;
        $other = $userId === $this->student_id ? $this->mentor : $this->student;

        return [
            'id' => $this->id,
            'subject' => $this->subject,
            'last_message_at' => $this->last_message_at?->toIso8601String(),
            'mentor_slug' => $this->whenLoaded('mentorProfile', fn () => $this->mentorProfile?->slug),
            'counterpart' => [
                'id' => $other?->id,
                'name' => $other?->name,
                'role' => $other?->role,
            ],
            'unread_count' => $this->unread_count ?? 0,
            'last_message' => $this->whenLoaded('messages', function () {
                $last = $this->messages->last();

                return $last ? [
                    'id' => $last->id,
                    'body' => $last->body,
                    'sender_id' => $last->sender_id,
                    'created_at' => $last->created_at?->toIso8601String(),
                ] : null;
            }),
        ];
    }
}
