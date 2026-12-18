<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OnboardingField extends Model
{
    public const TYPES = ['text', 'textarea', 'number', 'date', 'select', 'multiselect', 'radio', 'checkbox'];

    protected $fillable = ['audience', 'key', 'type', 'core', 'locked', 'target', 'labels', 'help', 'options', 'required', 'enabled', 'sort_order'];

    protected function casts(): array
    {
        return ['core' => 'boolean', 'locked' => 'boolean', 'required' => 'boolean', 'enabled' => 'boolean', 'labels' => 'array', 'help' => 'array', 'options' => 'array', 'sort_order' => 'integer'];
    }

    public function scopeFor($q, string $audience)
    {
        return $q->where('audience', $audience)->orderBy('sort_order')->orderBy('id');
    }
}
