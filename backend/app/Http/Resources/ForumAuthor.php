<?php

namespace App\Http\Resources;

use App\Models\User;

/** Public author block shared by thread and reply resources. */
class ForumAuthor
{
    public static function toArray(?User $user): array
    {
        $profile = $user?->role === 'mentor' ? $user->mentorProfile : null;

        return [
            'id' => $user?->id,
            'name' => $user?->name ?? 'Unknown',
            'role' => $user?->role,
            // The Mentor badge is only for mentors whose profile was approved.
            'mentor_verified' => $profile?->verification_status === 'approved',
        ];
    }
}
