<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SessionReviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'session_id' => $this->mentor_session_id,
            'rating' => $this->rating,
            'recommend' => $this->recommend,
            'comment' => $this->comment,
            'tags' => $this->tags ?? [],
            'status' => $this->status,
            // PROVIDER-R-1: true once an admin has ruled on a reported review; the provider cannot report it again.
            'admin_reviewed' => $this->admin_reviewed_at !== null,
            'student' => [
                'id' => $this->student_id,
                'name' => $this->whenLoaded('student', fn () => $this->student?->name),
            ],
            'mentor_slug' => $this->whenLoaded('mentorProfile', fn () => $this->mentorProfile?->slug),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
