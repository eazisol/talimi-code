<?php

namespace App\Policies;

use App\Models\Lecture;
use App\Models\User;

class LecturePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Lecture $lecture): bool
    {
        return $user->id === $lecture->user_id;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function delete(User $user, Lecture $lecture): bool
    {
        return $user->id === $lecture->user_id;
    }
}
