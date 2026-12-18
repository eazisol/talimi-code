<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CommissionSetting extends Model
{
    protected $fillable = ['model', 'percentage_rate', 'fixed_fee_cents', 'currency', 'note', 'changed_by'];

    protected function casts(): array
    {
        return ['percentage_rate' => 'float', 'fixed_fee_cents' => 'integer'];
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }

    public static function active(): ?self
    {
        return static::query()->latest('id')->first();
    }
}
