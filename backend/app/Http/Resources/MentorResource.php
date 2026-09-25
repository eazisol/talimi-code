<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MentorResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $this->whenLoaded('user') ?: $this->user;

        return [
            'id' => $this->slug,
            'profile_id' => $this->id,
            'user_id' => $this->user_id,
            'name' => $user?->name,
            'initials' => $this->initialsFor($user?->name ?? ''),
            'avatar_url' => $user?->avatar_path ? route('profile.avatar', absolute: true) : null,
            'profession' => $this->profession,
            'field' => $this->field,
            'university' => $this->university,
            'degree' => $this->degree,
            'bio' => $this->bio,
            'experience' => $this->experience,
            'languages' => $this->languages ?? [],
            'tags' => $this->tags ?? [],
            'chat_price' => round($this->chat_price_cents / 100, 2),
            'zoom_price' => round($this->zoom_price_cents / 100, 2),
            'chat_price_cents' => $this->chat_price_cents,
            'zoom_price_cents' => $this->zoom_price_cents,
            'timezone' => $this->timezone,
            'rating' => $this->rating_avg,
            'reviews' => $this->rating_count,
            'verification_status' => $this->verification_status,
            'is_listed' => $this->is_listed,
            'availability' => MentorAvailabilityResource::collection($this->whenLoaded('availability')),
            'created_at' => $this->created_at,
        ];
    }

    private function initialsFor(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $letters = array_map(fn ($p) => mb_strtoupper(mb_substr($p, 0, 1)), array_slice($parts, 0, 2));

        return implode('', $letters);
    }
}
