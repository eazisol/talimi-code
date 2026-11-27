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
            // short-lived signed image links: a share link shows the images, a leaked image path alone does not
            'content_html' => \App\Support\SummaryImageUrls::sign($this->content_html, (int) $this->id, \App\Support\SummaryImageUrls::SHARE_TTL_MINUTES),
            'content_markdown' => $this->content_markdown,
            'language' => $this->language,
            'created_at' => $this->created_at,
        ];
    }
}
