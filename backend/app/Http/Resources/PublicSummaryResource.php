<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PublicSummaryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'title' => $this->title,
            'content_html' => $this->content_html,
            'content_markdown' => $this->content_markdown,
            'language' => $this->language,
            'created_at' => $this->created_at,
        ];
    }
}
