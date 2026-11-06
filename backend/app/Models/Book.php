<?php

namespace App\Models;

use App\Services\LectureIntake;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

class Book extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id', 'course_id', 'title', 'author', 'language', 'pages', 'file_path', 'file_size', 'mime',
    ];

    protected $casts = [
        'pages' => 'integer',
        'file_size' => 'integer',
    ];

    /**
     * Validation rules for a book's language. Same contract as lectures
     * (LectureIntake::LANGUAGE_RULE): a known code ("en", "he", ...) or a
     * language name typed through the "Other" option, letters only, max 64.
     * The bare "other" placeholder means the free text was left empty.
     */
    public static function languageRules(): array
    {
        return [
            ...explode('|', LectureIntake::LANGUAGE_RULE),
            function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_string($value) && mb_strtolower(trim($value)) === 'other') {
                    $fail("Type the book's language, or pick one from the list.");
                }
            },
        ];
    }

    /** Collapse whitespace before validation so max:64 applies to what is stored. */
    public static function cleanLanguageInput(mixed $language): mixed
    {
        return is_string($language) ? trim((string) preg_replace('/\s+/u', ' ', $language)) : $language;
    }

    /**
     * Known codes are stored lowercased, typed names as trimmed text (via the
     * lecture normaliser). Empty or "auto" means "not set" for a book.
     */
    public static function normalizeLanguage(?string $language): ?string
    {
        $normalized = LectureIntake::normalizeLanguage($language);

        return $normalized === 'auto' ? null : $normalized;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function lectures(): HasMany
    {
        return $this->hasMany(Lecture::class);
    }

    public function getDownloadUrl(): string
    {
        return Storage::disk('private')->url($this->file_path);
    }
}
