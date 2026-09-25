<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class College extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'country'];

    public function majors(): BelongsToMany
    {
        return $this->belongsToMany(Major::class, 'college_major');
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
