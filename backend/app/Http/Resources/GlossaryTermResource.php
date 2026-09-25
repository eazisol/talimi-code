<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class GlossaryTermResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'term' => $this->term,
            'definition' => $this->definition,
            'source' => $this->source,
            'summary_id' => $this->summary_id,
            'summary_title' => $this->whenLoaded('summary', fn () => $this->summary?->title),
            'created_at' => $this->created_at,
        ];
    }
}
