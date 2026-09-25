<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SummaryShare extends Model
{
    use HasFactory;

    protected $fillable = ['summary_id', 'token', 'expires_at'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
        ];
    }

    public function summary(): BelongsTo
    {
        return $this->belongsTo(Summary::class);
    }
}
