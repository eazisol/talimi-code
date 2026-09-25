<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DashboardResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'user' => new UserResource($this->resource['user']),
            'usage' => $this->resource['usage'],
            'plan' => new PlanResource($this->resource['plan']),
            'stats' => [
                'courses_count' => $this->resource['stats']['courses_count'] ?? 0,
                'lectures_count' => $this->resource['stats']['lectures_count'] ?? 0,
                'summaries_count' => $this->resource['stats']['summaries_count'] ?? 0,
                'flashcards_count' => $this->resource['stats']['flashcards_count'] ?? 0,
            ],
        ];
    }
}
