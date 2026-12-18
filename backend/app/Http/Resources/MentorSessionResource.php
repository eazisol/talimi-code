<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MentorSessionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'status' => $this->status,
            'scheduled_at' => $this->scheduled_at?->toIso8601String(),
            'date' => $this->scheduled_at?->toDateString(),
            'time' => $this->scheduled_at?->format('H:i'),
            'duration_minutes' => $this->duration_minutes,
            'timezone' => $this->timezone,
            'topic' => $this->topic,
            'note' => $this->note,
            'meeting_url' => $this->meeting_url,
            'price' => round($this->price_cents / 100, 2),
            'price_cents' => $this->price_cents,
            'currency' => (string) config('billing.stripe.session_currency', 'USD'),
            'payment_status' => $this->payment_status,
            'cancel_reason' => $this->cancel_reason,
            'mentor' => [
                'id' => $this->mentor_id,
                'slug' => $this->whenLoaded('mentorProfile', fn () => $this->mentorProfile?->slug),
                'name' => $this->whenLoaded('mentor', fn () => $this->mentor?->name),
            ],
            'student' => [
                'id' => $this->student_id,
                'name' => $this->whenLoaded('student', fn () => $this->student?->name),
                'email' => $this->whenLoaded('student', fn () => $this->student?->emailVisibleTo($request->user()) ? $this->student->email : null),
            ],
            'review' => $this->whenLoaded('review', fn () => $this->review ? [
                'id' => $this->review->id,
                'rating' => $this->review->rating,
                'comment' => $this->review->comment,
                'tags' => $this->review->tags ?? [],
                'status' => $this->review->status,
            ] : null),
            'created_at' => $this->created_at,
        ];
    }
}
