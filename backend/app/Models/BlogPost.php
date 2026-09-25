<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BlogPost extends Model
{
    protected $fillable = [
        'slug', 'title', 'excerpt', 'body', 'category', 'cover_url',
        'author_name', 'author_id', 'read_minutes', 'featured', 'status', 'published_at',
    ];

    protected function casts(): array
    {
        return [
            'featured' => 'boolean',
            'read_minutes' => 'integer',
            'published_at' => 'datetime',
        ];
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}
