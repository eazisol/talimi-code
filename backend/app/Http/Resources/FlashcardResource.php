<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FlashcardResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'front' => $this->front,
            'back' => $this->back,
            'repetitions' => (int) $this->repetitions,
            'interval_days' => (int) $this->interval_days,
            'ease_factor' => (float) ($this->ease_factor ?? 2.5),
            'due_at' => $this->due_at?->toIso8601String(),
        ];
    }
}
