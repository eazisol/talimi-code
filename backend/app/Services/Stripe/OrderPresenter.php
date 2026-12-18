<?php

namespace App\Services\Stripe;

use App\Models\Order;

/** One JSON shape for an order/transaction, for the buyer (history, invoice) and for administrators. Never contains keys or secrets. */
class OrderPresenter
{
    /** @return array<string,mixed> */
    public static function present(Order $o, bool $admin = false): array
    {
        $snap = (array) $o->pricing_snapshot;
        $row = [
            'id' => $o->id,
            'reference' => $o->invoice_number ?: 'ORD-'.str_pad((string) $o->id, 5, '0', STR_PAD_LEFT),
            'invoice_number' => $o->invoice_number,
            'kind' => $o->kind,
            'status' => $o->status,
            'provider' => $o->provider,
            'mode' => $o->mode,
            'item' => match ($o->kind) { 'session' => $o->session?->topic ?: 'Session', 'chat_package' => $o->chatOffer?->title ?: 'Chat payment', default => $o->plan?->name ?? 'Subscription' },
            'plan_code' => $o->plan?->code,
            'billing_interval' => $o->billing_interval,
            'currency' => $o->currency,
            'buyer_total_minor' => (int) ($o->buyer_total_minor ?? $o->amount_cents),
            'refunded_minor' => (int) $o->refunded_minor,
            'breakdown' => $snap ? [
                'price_net_minor' => (int) ($snap['price_net_minor'] ?? 0), 'vat_minor' => (int) ($snap['vat_minor'] ?? 0),
                'processing_fee_minor' => (int) ($snap['processing_fee_minor'] ?? 0) + (int) ($snap['processing_fee_vat_minor'] ?? 0),
                'buyer_total_minor' => (int) ($snap['buyer_total_minor'] ?? 0), 'vat_rate_bps' => (int) ($snap['snapshot']['vat_rate_bps'] ?? 0), 'vat_mode' => $snap['snapshot']['vat_mode'] ?? null,
                'provisional' => (bool) ($snap['provisional'] ?? true),
            ] : null,
            'receipt_url' => $o->receipt_url,
            'failure_message' => in_array($o->status, ['failed', 'expired', 'canceled', 'disputed'], true) ? $o->failure_message : null,
            'retryable' => $o->provider === 'stripe' && in_array($o->status, ['failed', 'expired', 'canceled'], true),
            'paid_at' => $o->paid_at?->toIso8601String(),
            'created_at' => $o->created_at?->toIso8601String(),
        ];
        if ($admin) {
            $row += [
                'buyer' => $o->user?->name, 'buyer_email' => $o->user?->email, 'commission_minor' => (int) $o->commission_minor, 'provider_net_minor' => (int) $o->provider_net_minor,
                'stripe_session_id' => $o->stripe_session_id, 'stripe_payment_intent_id' => $o->stripe_payment_intent_id, 'stripe_subscription_id' => $o->stripe_subscription_id,
                'stripe_invoice_id' => $o->stripe_invoice_id, 'failure_code' => $o->failure_code, 'session_id' => $o->session_id,
                'provider_name' => $o->kind === 'session' ? $o->session?->mentor?->name : null,
                'refunds' => $o->relationLoaded('refunds') ? $o->refunds->map(fn ($r) => ['id' => $r->id, 'amount_minor' => $r->amount_minor, 'status' => $r->status, 'reason' => $r->reason, 'note' => $r->note, 'commission_returned_minor' => $r->commission_returned_minor, 'provider_clawback_minor' => $r->provider_clawback_minor, 'created_at' => $r->created_at?->toIso8601String()])->values() : [],
            ];
        }

        return $row;
    }
}
