<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ForumReplyResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'thread_id' => $this->thread_id,
            'body' => $this->body,
            'author' => [
                'id' => $this->user?->id,
                'name' => $this->user?->name ?? 'Unknown',
                'role' => $this->user?->role,
            ],
            'can_delete' => $request->user() && ($request->user()->id === $this->user_id || $request->user()->role === 'admin'),
            'created_at' => $this->created_at,
        ];
    }
}
