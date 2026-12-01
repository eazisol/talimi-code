<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PlanResource extends JsonResource
{
    /**
     * C-05: the quota lines shown to people are generated from the SAME plan features that enforce the limits
     * (uploads_per_week, max_lecture_minutes), so marketing text can never disagree with what is enforced.
     * Other highlight lines are returned as stored.
     *
     * @return array<int, string>
     */
    private function syncedHighlights(): array
    {
        $lines = array_values((array) ($this->highlights ?? []));
        $features = (array) ($this->features ?? []);
        $weekly = $features['uploads_per_week'] ?? null;
        $minutes = $features['max_lecture_minutes'] ?? null;

        $out = [];
        foreach ($lines as $line) {
            if (is_numeric($weekly) && (int) $weekly > 0 && preg_match('/^\s*(up to\s+)?\d+\s+(lectures?|recordings?)\s*\/\s*(week|month)\s*$/i', (string) $line)) {
                $line = (int) $weekly.' lectures / week';
            } elseif (is_numeric($minutes) && (int) $minutes > 0 && preg_match('/^\s*up to\s+\d+\s+minutes?\s+per\s+(lecture|recording)\s*$/i', (string) $line)) {
                $line = 'Up to '.(int) $minutes.' minutes per lecture';
            }
            $out[] = $line;
        }

        return $out;
    }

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
            'highlights' => $this->syncedHighlights(),
            'featured' => (bool) $this->featured,
        ];
    }
}
