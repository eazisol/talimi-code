<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SummaryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'lecture_id' => $this->lecture_id,
            'title' => $this->title,
            'content_markdown' => $this->when($request->user()?->id === $this->lecture->user_id, $this->content_markdown),
            'content_html' => $this->when($request->user()?->id === $this->lecture->user_id, fn () => \App\Support\SummaryImageUrls::sign($this->content_html, (int) $this->id)),
            'transcript' => $this->when($request->user()?->id === $this->lecture->user_id, $this->transcript),
            'language' => $this->language,
            'tokens_used' => $this->tokens_used,
            'model' => $this->model,
            'created_at' => $this->created_at,
            // Metadata the summaries list and the summary page render. The lecture
            // status is what separates "Completed" from "Processing" in the UI, so it
            // must travel with every summary rather than being guessed client-side.
            'lecture' => $this->whenLoaded('lecture', fn () => [
                'id' => $this->lecture->id,
                'lecture_no' => $this->lecture->lecture_no,
                'duration_seconds' => $this->lecture->duration_seconds,
                'status' => $this->lecture->status->value,
                'progress_hint' => $this->lecture->getProgressHint(),
            ]),
            'course' => $this->whenLoaded('lecture', fn () => $this->lecture->relationLoaded('course') && $this->lecture->course
                ? new CourseResource($this->lecture->course)
                : null),
            'deck_id' => $this->whenLoaded('lecture', fn () => $this->lecture->relationLoaded('flashcardDeck')
                ? $this->lecture->flashcardDeck?->id
                : null),
            'folders' => $this->whenLoaded('folderItems', fn () => $this->folderItems
                ->filter(fn ($item) => $item->relationLoaded('folder') && $item->folder)
                ->map(fn ($item) => ['id' => $item->folder->id, 'name' => $item->folder->name])
                ->unique('id')
                ->values()),
        ];
    }
}
