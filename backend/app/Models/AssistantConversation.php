<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class AssistantConversation extends Model
{
    /** Turns the model is reminded of when answering the next message. */
    public const CONTEXT_TURNS = 8;

    protected $fillable = ['user_id', 'title', 'locale', 'messages'];

    protected function casts(): array
    {
        return ['messages' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** A conversation is named after its opening question. */
    public static function titleFor(string $firstMessage): string
    {
        return Str::limit(trim(preg_replace('/\s+/', ' ', $firstMessage) ?? ''), 80, '…');
    }

    /** @param  array{role: string, text: string}  $turn */
    public function addTurn(array $turn): void
    {
        $messages = $this->messages ?? [];
        $messages[] = $turn + ['at' => now()->toIso8601String()];
        $this->messages = $messages;
    }
}
