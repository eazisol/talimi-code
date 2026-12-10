<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CollegeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'country' => $this->country,
            'name_ar' => $this->name_ar,
            'name_he' => $this->name_he,
            'type' => $this->type,
            'is_active' => (bool) $this->is_active,
            'sort_order' => (int) $this->sort_order,
            'names_reviewed' => (bool) $this->names_reviewed,
            'major_ids' => $this->whenLoaded(
                'majors',
                fn () => $this->majors->pluck('id')->map(fn ($id) => (string) $id)->all(),
            ),
            'majors' => MajorResource::collection($this->whenLoaded('majors')),
        ];
    }
}
