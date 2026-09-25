<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PlanResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'description' => $this->description,
            'price_cents' => $this->price_cents,
            'verified_price_cents' => $this->verified_price_cents,
            'price' => number_format($this->price_cents / 100, 2),
            'currency' => 'USD',
            'interval' => $this->interval,
            'features' => $this->features,
            'highlights' => $this->highlights ?? [],
            'featured' => (bool) $this->featured,
        ];
    }
}
