<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiPricingRate extends Model
{
    protected $fillable = ['provider', 'model', 'unit', 'price_micros_per_million', 'currency', 'status', 'effective_from', 'source_url', 'note', 'created_by'];

    protected function casts(): array
    {
        return ['effective_from' => 'datetime', 'price_micros_per_million' => 'integer'];
    }
}
