<?php

namespace App\Policies;

use App\Models\Summary;
use App\Models\User;

class SummaryPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Summary $summary): bool
    {
        return $user->id === $summary->lecture->user_id;
    }

    public function update(User $user, Summary $summary): bool
    {
        return $user->id === $summary->lecture->user_id;
    }

    public function delete(User $user, Summary $summary): bool
    {
        return $user->id === $summary->lecture->user_id;
    }

    public function move(User $user, Summary $summary): bool
    {
        return $user->id === $summary->lecture->user_id;
    }

    public function share(User $user, Summary $summary): bool
    {
        return $user->id === $summary->lecture->user_id;
    }

    public function pdf(User $user, Summary $summary): bool
    {
        return $user->id === $summary->lecture->user_id;
    }
}
