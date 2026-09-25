<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One node of the Talimi Assistant option tree. A node with children acts as a
 * submenu; a node with a `route` navigates the user somewhere.
 */
class ChatbotOption extends Model
{
    /** Locales every translated field is stored under. */
    public const LOCALES = ['en', 'ar', 'he'];

    protected $fillable = [
        'parent_id', 'role', 'label', 'hint', 'icon', 'route', 'sort_order', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'label' => 'array',
            'hint' => 'array',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('sort_order')->orderBy('id');
    }

    public function activeChildren(): HasMany
    {
        return $this->children()->where('is_active', true);
    }

    /** Eager-loads the whole subtree in one go, at any depth. */
    public function childrenRecursive(): HasMany
    {
        return $this->children()->with('childrenRecursive');
    }

    public function activeChildrenRecursive(): HasMany
    {
        return $this->activeChildren()->with('activeChildrenRecursive');
    }

    /**
     * Pick the best string out of a translations map, falling back to English
     * and then to any locale that actually has text.
     */
    public static function translate(?array $translations, string $locale): ?string
    {
        if (! $translations) {
            return null;
        }

        foreach ([$locale, 'en'] as $candidate) {
            $value = trim((string) ($translations[$candidate] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        foreach ($translations as $value) {
            $value = trim((string) $value);
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }
}
