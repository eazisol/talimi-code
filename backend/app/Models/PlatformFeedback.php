<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlatformFeedback extends Model
{
    protected $table = 'platform_feedback';

    public const STATUSES = ['new', 'reviewed', 'resolved', 'dismissed'];

    public const CATEGORIES = ['general', 'complaint', 'suggestion'];

    protected $fillable = ['user_id', 'anonymous', 'category', 'about_user_id', 'message', 'status', 'admin_note', 'handled_by'];

    protected function casts(): array
    {
        return ['anonymous' => 'boolean'];
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function about(): BelongsTo
    {
        return $this->belongsTo(User::class, 'about_user_id');
    }
}
