<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProviderProfession extends Model
{
    protected $fillable = ['key', 'name_en', 'name_ar', 'name_he', 'enabled', 'regulated', 'sort_order'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'regulated' => 'boolean', 'sort_order' => 'integer'];
    }
}
