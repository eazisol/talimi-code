<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Casts\SummaryHtml;

class Summary extends Model
{
    use HasFactory;

    protected $fillable = [
        'lecture_id', 'title', 'content_markdown', 'content_html', 'transcript', 'language', 'tokens_used', 'model',
        // Batch 9 / CM-B9 — source tracking (nullable; existing rows unaffected)
        'source', 'source_ref',
        // WhatsApp user_id FK (summaries created from WhatsApp are user-scoped)
        'user_id',
    ];

    protected $casts = [
        'tokens_used' => 'integer',
        // Sanitized on write so no caller can persist unsafe markup.
        'content_html' => SummaryHtml::class,
    ];

    /**
     * Whether the editor has saved a rich-text body. When false, consumers
     * fall back to the markdown the AI pipeline produced.
     */
    public function hasRichContent(): bool
    {
        return filled($this->content_html);
    }

    public function lecture(): BelongsTo
    {
        return $this->belongsTo(Lecture::class);
    }

    public function quizzes(): HasMany
    {
        return $this->hasMany(Quiz::class);
    }

    public function folderItems(): HasMany
    {
        return $this->hasMany(FolderItem::class);
    }

    public function shares(): HasMany
    {
        return $this->hasMany(SummaryShare::class);
    }
}
