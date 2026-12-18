<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Subscription extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id', 'plan_id', 'status', 'started_at', 'ends_at', 'external_ref', 'cancel_requested_at', 'stripe_subscription_id', 'billing_interval', 'currency', 'pending_plan_id', 'pending_change_at', 'payment_state', 'pricing_snapshot', 'buyer_total_minor', 'stripe_mode'
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ends_at' => 'datetime',
            'cancel_requested_at' => 'datetime',
            'pending_change_at' => 'datetime',
            'pricing_snapshot' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function isActive(): bool
    {
        return $this->status === 'active' && $this->ends_at?->isFuture();
    }
}
