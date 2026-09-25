<?php

use App\Models\Conversation;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('conversation.{conversationId}', function ($user, int $conversationId): bool {
    return Conversation::query()
        ->whereKey($conversationId)
        ->where(fn ($query) => $query
            ->where('student_id', $user->id)
            ->orWhere('mentor_id', $user->id))
        ->exists();
});

Broadcast::channel('user.{userId}', function ($user, int $userId): bool {
    return (int) $user->id === $userId;
});
