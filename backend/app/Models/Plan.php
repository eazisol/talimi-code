<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Plan extends Model
{
    use HasFactory;

    protected $fillable = ['code', 'name', 'description', 'price_cents', 'verified_price_cents', 'interval', 'features', 'highlights', 'featured', 'sort_order', 'status', 'translations', 'prices', 'trial_days', 'trial_requires_card', 'annual_discount_percent', 'verified_student_discount_percent', 'community_access', 'audience'];

    protected function casts(): array
    {
        return [
            'price_cents' => 'integer',
            'verified_price_cents' => 'integer',
            'features' => 'array',
            'highlights' => 'array',
            'featured' => 'boolean',
            'sort_order' => 'integer',
            'translations' => 'array',
            'prices' => 'array',
            'trial_days' => 'integer',
            'trial_requires_card' => 'boolean',
            'annual_discount_percent' => 'float',
            'verified_student_discount_percent' => 'float',
            'community_access' => 'boolean',
        ];
    }

    /** Plans people can see and buy. Draft and archived plans stay in the database for history but are never offered. */
    public function scopePublic($q)
    {
        return $q->where('status', 'active');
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
