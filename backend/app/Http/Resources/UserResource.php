<?php

namespace App\Http\Resources;

use App\Services\ProviderAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'username' => $this->username,
            'email' => $this->email,
            'phone' => $this->phone,
            'role' => $this->role,
            'locale' => $this->locale,
            'country' => $this->country,
            'college_id' => $this->college_id,
            'major_id' => $this->major_id,
            'study_year' => $this->study_year,
            'bio' => $this->bio,
            'show_email' => (bool) $this->show_email,
            'accept_message_requests' => (bool) $this->accept_message_requests,
            'avatar_path' => $this->avatar_path,
            'avatar_url' => $this->avatar_path ? route('profile.avatar', absolute: true) : null,
            'level' => $this->level,
            'status' => $this->status,
            'notification_preferences' => $this->notificationPreferences(),
            'provider_plan_active' => (bool) $this->provider_plan_active,
            // Verification + plan state so the app can gate provider pages client-side.
            'provider' => $this->when(
                $this->role === 'mentor',
                fn () => app(ProviderAccess::class)->publicStatus($this->resource),
            ),
            'college' => new CollegeResource($this->whenLoaded('college')),
            'major' => new MajorResource($this->whenLoaded('major')),
            'created_at' => $this->created_at,
        ];
    }
}
