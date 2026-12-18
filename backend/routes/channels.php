<?php

use App\Models\Conversation;
use Illuminate\Support\Facades\Broadcast;

// The id arrives as a raw string from the client-supplied channel name. A strict `int`
// parameter threw a TypeError (HTTP 500) for e.g. "private-user.abc", so validate instead
// and answer with a normal denial.
Broadcast::channel('conversation.{conversationId}', function ($user, $conversationId): bool {
    if (! ctype_digit((string) $conversationId)) {
        return false;
    }

    return Conversation::query()
        ->whereKey((int) $conversationId)
        ->where(fn ($query) => $query
            ->where('student_id', $user->id)
            ->orWhere('mentor_id', $user->id))
        ->exists();
});

Broadcast::channel('user.{userId}', function ($user, $userId): bool {
    return ctype_digit((string) $userId) && (int) $user->id === (int) $userId;
});

// Isolated Admin > Integrations Reverb delivery test (never shares the notifications channel).
Broadcast::channel('integration.reverb-test.{userId}', function ($user, $userId): bool {
    return ctype_digit((string) $userId) && (int) $user->id === (int) $userId;
});
