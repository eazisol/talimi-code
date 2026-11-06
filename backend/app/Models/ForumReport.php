<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ForumReport extends Model
{
    use HasFactory;

    protected $fillable = ['user_id', 'target_type', 'target_id', 'target_ref', 'target_title', 'reason', 'note', 'status', 'action'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
