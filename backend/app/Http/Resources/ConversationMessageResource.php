<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ConversationMessageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'conversation_id' => $this->conversation_id,
            'sender_id' => $this->sender_id,
            'sender_name' => $this->whenLoaded('sender', fn () => $this->sender?->name),
            'body' => $this->body,
            'read_at' => $this->read_at?->toIso8601String(),
            'offer' => $this->relationLoaded('offer') && $this->offer ? (new ChatOfferResource($this->offer))->resolve() : null,
            'meeting' => $this->relationLoaded('meeting') && $this->meeting ? (new ZoomMeetingResource($this->meeting->loadMissing(['provider', 'student'])))->resolve() : null,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
