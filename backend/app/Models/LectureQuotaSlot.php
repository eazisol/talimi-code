<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One weekly lecture allowance slot held by one lecture (see UploadQuota). */
class LectureQuotaSlot extends Model
{
    protected $fillable = ['user_id', 'week_start', 'slot', 'lecture_id'];

    protected function casts(): array
    {
        // week_start stays the plain 'Y-m-d' string: casting it to a date would store a timestamp and weaken the unique key
        return ['slot' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function lecture(): BelongsTo
    {
        return $this->belongsTo(Lecture::class);
    }
}
