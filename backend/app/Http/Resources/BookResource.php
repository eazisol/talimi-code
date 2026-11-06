<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BookResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'author' => $this->author,
            'language' => $this->language,
            'pages' => $this->pages,
            'course_id' => $this->course_id,
            'course' => $this->whenLoaded('course', fn () => [
                'id' => $this->course->id,
                'name' => $this->course->name,
                'color' => $this->course->color,
            ]),
            'summaries_count' => $this->when(
                isset($this->summaries_count),
                fn () => (int) $this->summaries_count
            ),
            'file_size' => $this->file_size,
            'mime' => $this->mime,
            'created_at' => $this->created_at,
        ];
    }
}
