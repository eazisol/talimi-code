<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class College extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'country', 'name_ar', 'name_he', 'type', 'is_active', 'sort_order', 'names_reviewed'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'names_reviewed' => 'boolean', 'sort_order' => 'integer'];
    }

    public function scopeActive($q)
    {
        return $q->where('is_active', true);
    }

    public function majors(): BelongsToMany
    {
        return $this->belongsToMany(Major::class, 'college_major');
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
