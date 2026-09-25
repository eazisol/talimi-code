<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BlogPostResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'title' => $this->title,
            'excerpt' => $this->excerpt,
            'body' => $this->body,
            'category' => $this->category,
            'cover_url' => $this->cover_url,
            'author' => $this->author_name ?? $this->author?->name,
            'read_minutes' => $this->read_minutes,
            'featured' => (bool) $this->featured,
            'status' => $this->status,
            'published_at' => optional($this->published_at)->toDateString(),
            'created_at' => optional($this->created_at)->toDateString(),
        ];
    }
}
