<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Order extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id', 'plan_id', 'amount_cents', 'currency', 'status', 'provider', 'provider_ref',
        'kind', 'session_id', 'billing_interval', 'pricing_snapshot', 'buyer_total_minor', 'vat_minor', 'processing_fee_minor', 'commission_minor',
        'provider_net_minor', 'refunded_minor', 'mode', 'chat_offer_id', 'stripe_session_id', 'stripe_payment_intent_id', 'stripe_subscription_id', 'stripe_invoice_id',
        'stripe_charge_id', 'invoice_number', 'receipt_url', 'failure_code', 'failure_message', 'retry_of', 'paid_at', 'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'pricing_snapshot' => 'array',
            'paid_at' => 'datetime',
            'expires_at' => 'datetime',
            'refunded_minor' => 'integer',
            'buyer_total_minor' => 'integer',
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

    public function refunds(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(OrderRefund::class);
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(MentorSession::class, 'session_id');
    }

    public function chatOffer(): BelongsTo
    {
        return $this->belongsTo(ChatOffer::class, 'chat_offer_id');
    }

    public function refundableMinor(): int
    {
        return max(0, (int) ($this->buyer_total_minor ?? $this->amount_cents) - (int) $this->refunded_minor);
    }
}
