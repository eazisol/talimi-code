<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudyActivity extends Model
{
    protected $fillable = ['user_id', 'activity_date', 'seconds', 'events'];

    // activity_date is kept as a plain Y-m-d string so lookups by day match exactly.
    protected function casts(): array
    {
        return ['seconds' => 'integer', 'events' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
