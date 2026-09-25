<?php

namespace App\Policies;

use App\Models\FlashcardDeck;
use App\Models\User;

class FlashcardDeckPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, FlashcardDeck $deck): bool
    {
        return $user->id === $deck->user_id;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, FlashcardDeck $deck): bool
    {
        return $user->id === $deck->user_id;
    }

    public function delete(User $user, FlashcardDeck $deck): bool
    {
        return $user->id === $deck->user_id;
    }
}
