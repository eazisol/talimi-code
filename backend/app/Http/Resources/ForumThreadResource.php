<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ForumThreadResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'category' => $this->category,
            'body' => $this->body,
            'pinned' => (bool) $this->pinned,
            'status' => $this->status,
            'author' => [
                ...ForumAuthor::toArray($this->user),
                'level' => $this->user?->study_year
                    ? $this->user->study_year.ordinalSuffix($this->user->study_year).' Year'
                    : null,
                // Locale-neutral value: the client renders the year label in the viewer's language.
                'study_year' => $this->user?->study_year ? (int) $this->user->study_year : null,
            ],
            'upvotes' => (int) ($this->upvotes_count ?? 0),
            'likes' => (int) ($this->likes_count ?? 0),
            'saves' => (int) ($this->saves_count ?? 0),
            'replies_count' => (int) ($this->replies_count ?? $this->whenLoaded('replies', fn () => $this->replies->count(), 0)),
            'viewer' => [
                'upvoted' => (bool) ($this->viewer_upvoted ?? false),
                'liked' => (bool) ($this->viewer_liked ?? false),
                'saved' => (bool) ($this->viewer_saved ?? false),
            ],
            'can_edit' => (bool) ($request->user() && $request->user()->id === $this->user_id),
            'can_delete' => $request->user() && ($request->user()->id === $this->user_id || $request->user()->role === 'admin'),
            'replies' => ForumReplyResource::collection($this->whenLoaded('replies')),
            'last_activity_at' => $this->replies_max_created_at ?? $this->created_at,
            'created_at' => $this->created_at,
        ];
    }
}

if (! function_exists('ordinalSuffix')) {
    function ordinalSuffix(int $n): string
    {
        if (in_array($n % 100, [11, 12, 13], true)) {
            return 'th';
        }

        return match ($n % 10) {
            1 => 'st',
            2 => 'nd',
            3 => 'rd',
            default => 'th',
        };
    }
}
