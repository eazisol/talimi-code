<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FolderItem extends Model
{
    use HasFactory;

    protected $fillable = ['folder_id', 'summary_id', 'text', 'source'];

    public function folder(): BelongsTo
    {
        return $this->belongsTo(Folder::class);
    }

    public function summary(): BelongsTo
    {
        return $this->belongsTo(Summary::class);
    }
}
