<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserAssistantPreference extends Model
{
    protected $table = 'assistant_preferences';

    protected $fillable = [
        'user_id',
        'personal_context_enabled',
        'reminders_enabled',
        'wellbeing_suggestions_enabled',
        'wellbeing_consented_at',
    ];

    protected function casts(): array
    {
        return [
            'personal_context_enabled' => 'boolean',
            'reminders_enabled' => 'boolean',
            'wellbeing_suggestions_enabled' => 'boolean',
            'wellbeing_consented_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Defaults used when the user has never saved preferences. */
    public static function defaultsFor(User $user): self
    {
        return new self([
            'user_id' => $user->id,
            'personal_context_enabled' => true,
            'reminders_enabled' => true,
            'wellbeing_suggestions_enabled' => false,
            'wellbeing_consented_at' => null,
        ]);
    }

    public function wellbeingAllowedByConfig(): bool
    {
        return (bool) config('services.assistant.wellbeing_enabled', false);
    }

    /** Soft study-balance tips only when flag, preference, and consent all agree. */
    public function wellbeingActive(): bool
    {
        return $this->wellbeingAllowedByConfig()
            && $this->wellbeing_suggestions_enabled
            && $this->wellbeing_consented_at !== null;
    }

    public function personalContextActive(): bool
    {
        return (bool) config('services.assistant.personal_context', true)
            && $this->personal_context_enabled;
    }
}
