<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupportReport extends Model
{
    public const STATUSES = ['open', 'in_progress', 'resolved'];

    protected $fillable = [
        'user_id', 'description', 'page', 'screenshot_path', 'user_agent', 'status', 'admin_note',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
