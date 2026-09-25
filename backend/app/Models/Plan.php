<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Plan extends Model
{
    use HasFactory;

    protected $fillable = ['code', 'name', 'description', 'price_cents', 'verified_price_cents', 'interval', 'features', 'highlights', 'featured', 'sort_order'];

    protected function casts(): array
    {
        return [
            'price_cents' => 'integer',
            'verified_price_cents' => 'integer',
            'features' => 'array',
            'highlights' => 'array',
            'featured' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }
}
