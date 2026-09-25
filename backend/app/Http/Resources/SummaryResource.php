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
            'content_html' => $this->when($request->user()?->id === $this->lecture->user_id, $this->content_html),
            'transcript' => $this->when($request->user()?->id === $this->lecture->user_id, $this->transcript),
            'language' => $this->language,
            'tokens_used' => $this->tokens_used,
            'model' => $this->model,
            'created_at' => $this->created_at,
        ];
    }
}
