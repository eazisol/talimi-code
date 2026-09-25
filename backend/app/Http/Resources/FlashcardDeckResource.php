<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FlashcardDeckResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'course_id' => $this->course_id,
            'lecture_id' => $this->lecture_id,
            'flashcards_count' => $this->whenCounted('flashcards'),
            'flashcards' => FlashcardResource::collection($this->whenLoaded('flashcards')),
            'cards' => FlashcardResource::collection($this->whenLoaded('flashcards')),
            'created_at' => $this->created_at,
        ];
    }
}
