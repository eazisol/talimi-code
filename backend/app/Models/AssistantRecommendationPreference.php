<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AssistantRecommendationPreference extends Model
{
    protected $fillable = ['user_id', 'enabled', 'expertise', 'language', 'available_only', 'max_price_cents', 'gender_preference',
        'reminder_frequency', 'recommendation_frequency'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'available_only' => 'boolean', 'max_price_cents' => 'integer'];
    }
}
