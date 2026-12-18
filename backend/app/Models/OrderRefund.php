<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderRefund extends Model
{
    protected $fillable = ['order_id', 'requested_by', 'amount_minor', 'currency', 'reason', 'status', 'stripe_refund_id', 'idempotency_key', 'commission_returned_minor', 'provider_clawback_minor', 'note', 'failure_reason', 'snapshot'];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'snapshot' => 'array'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
