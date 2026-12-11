<?php

namespace App\Services\Stripe;

use App\Models\AdminAuditLog;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\Subscription;
use App\Models\User;
use App\Services\RefundCalculator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Full and partial refunds (administrator only). Eligibility is computed from the STORED pricing snapshot via RefundCalculator and
 * shown to the administrator; the administrator's decision wins (an ineligible/manual-review result is a recommendation, never a
 * silent denial of legal consumer rights). Commission reversal follows billing.refunds.commission_reversal.
 */
class OrderRefundService
{
    public function __construct(private readonly ProviderLedger $ledger) {}

    /** @return array<string,mixed> policy recommendation for an amount (or the remaining balance) */
    public function quote(Order $order, ?int $amountMinor, string $reason): array
    {
        $snapshot = (array) $order->pricing_snapshot;
        $policy = $snapshot ? (new RefundCalculator())->quote($snapshot, $reason, $order->paid_at) : ['decision' => 'manual_review', 'note' => 'No price snapshot.'];
        $max = $order->refundableMinor();
        $amount = $amountMinor ?? $max;

        return ['decision' => $policy['decision'], 'note' => $policy['note'], 'policy_full_refund_minor' => $policy['buyer_refund_minor'] ?? 0, 'refundable_minor' => $max, 'amount_minor' => $amount, 'currency' => $order->currency] + $this->split($order, $amount);
    }

    /** @return array{commission_returned_minor: int, provider_clawback_minor: int} */
    private function split(Order $order, int $amount): array
    {
        $total = max(1, (int) $order->buyer_total_minor);
        $commission = (int) $order->commission_minor;
        $providerNet = (int) $order->provider_net_minor;
        $share = min(1.0, $amount / $total);
        $returned = match (config('billing.refunds.commission_reversal', 'proportional')) {
            'full' => $commission,
            'none' => 0,
            default => (int) round($commission * $share),
        };
        $returned = min($commission, $returned);
        $clawback = in_array($order->kind, ['session', 'chat_package'], true) ? min($providerNet, max(0, (int) round(($providerNet + $commission) * $share) - $returned)) : 0;

        return ['commission_returned_minor' => $returned, 'provider_clawback_minor' => $clawback];
    }

    public function refund(Order $order, User $admin, ?int $amountMinor, string $reason, ?string $note, bool $cancelSubscription = false): OrderRefund
    {
        if ($order->provider !== 'stripe' || ! $order->stripe_payment_intent_id) {
            throw new StripeApiException('Only a Stripe payment with a payment reference can be refunded here.', 422, 'not_refundable');
        }
        if (! in_array($order->status, ['paid', 'partially_refunded'], true)) {
            throw new StripeApiException('Only a paid order can be refunded.', 409, 'not_paid');
        }
        // a refund always goes through the environment the payment was taken in (never the other one)
        if (! StripeEnvironment::canManage((string) $order->mode)) {
            throw new StripeApiException('The '.($order->mode === 'live' ? 'live' : 'test').' Stripe environment of this payment is not available, so it cannot be refunded here.', 422, 'environment_unavailable');
        }
        $refund = DB::transaction(function () use ($order, $admin, $amountMinor, $reason, $note) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->first();
            $pendingMinor = (int) OrderRefund::where('order_id', $locked->id)->where('status', 'pending')->sum('amount_minor');
            $max = $locked->refundableMinor() - $pendingMinor;
            $amount = $amountMinor ?? $max;
            if ($amount <= 0 || $amount > $max) {
                throw new StripeApiException('The refund must be between 1 and '.$max.' (minor units).', 422, 'amount_invalid');
            }
            $quote = $this->quote($locked, $amount, in_array($reason, RefundCalculator::REASONS, true) ? $reason : 'buyer_requested');

            return OrderRefund::create([
                'order_id' => $locked->id, 'requested_by' => $admin->id, 'amount_minor' => $amount, 'currency' => $locked->currency, 'reason' => in_array($reason, RefundCalculator::REASONS, true) ? $reason : 'buyer_requested',
                'status' => 'pending', 'idempotency_key' => 'refund-'.$locked->id.'-'.Str::uuid(), 'commission_returned_minor' => $quote['commission_returned_minor'],
                'provider_clawback_minor' => $quote['provider_clawback_minor'], 'note' => $note ? mb_substr($note, 0, 255) : null, 'snapshot' => ['decision' => $quote['decision'], 'note' => $quote['note'], 'policy' => config('billing.refunds')],
            ]);
        });

        try {
            $r = StripeApi::fromConfig((string) $order->mode)->createRefund((string) $order->stripe_payment_intent_id, (int) $refund->amount_minor, $refund->idempotency_key, ['order_id' => (string) $order->id, 'refund_id' => (string) $refund->id]);
        } catch (StripeApiException $e) {
            $refund->update(['status' => 'failed', 'failure_reason' => mb_substr($e->stripeCode ?: $e->getMessage(), 0, 120)]);
            throw $e;
        }
        $refund->update(['stripe_refund_id' => (string) $r['id']]);
        if (in_array($r['status'] ?? '', ['succeeded', 'pending'], true)) {
            // Stripe confirms card refunds immediately ("succeeded") or shortly after ("pending" -> refund.updated webhook).
            if (($r['status'] ?? '') === 'succeeded') {
                $this->markSucceeded($refund);
            }
        } else {
            $refund->update(['status' => 'failed', 'failure_reason' => mb_substr((string) ($r['failure_reason'] ?? $r['status'] ?? 'failed'), 0, 120)]);
        }
        AdminAuditLog::create(['admin_id' => $admin->id, 'action' => 'order.refund', 'subject_type' => 'order', 'subject_id' => $order->id, 'before' => null, 'after' => ['refund_id' => $refund->id, 'amount_minor' => $refund->amount_minor, 'reason' => $refund->reason, 'status' => $refund->fresh()->status]]);

        if ($cancelSubscription && $order->kind === 'subscription' && $order->stripe_subscription_id) {
            try {
                StripeApi::fromConfig((string) $order->mode)->cancelSubscription($order->stripe_subscription_id);
                Subscription::where('stripe_subscription_id', $order->stripe_subscription_id)->update(['status' => 'canceled', 'ends_at' => now()]);
            } catch (StripeApiException) {
                // the refund stands; the administrator can cancel in Stripe
            }
        }

        return $refund->fresh();
    }

    /** Idempotent: only the first pending -> succeeded transition books the money movement. */
    public function markSucceeded(OrderRefund $refund): void
    {
        DB::transaction(function () use ($refund) {
            $r = OrderRefund::whereKey($refund->id)->lockForUpdate()->first();
            if ($r->status === 'succeeded') {
                return;
            }
            $r->update(['status' => 'succeeded']);
            $order = Order::whereKey($r->order_id)->lockForUpdate()->first();
            $refunded = (int) OrderRefund::where('order_id', $order->id)->where('status', 'succeeded')->sum('amount_minor');
            $order->update(['refunded_minor' => $refunded, 'status' => $refunded >= (int) $order->buyer_total_minor ? 'refunded' : 'partially_refunded']);
            if ($order->kind === 'session' && $refunded >= (int) $order->buyer_total_minor && $order->session) {
                $order->session->update(['payment_status' => 'refunded']);
            }
            if ($order->kind === 'chat_package' && $refunded >= (int) $order->buyer_total_minor && $order->chatOffer?->package) {
                app(\App\Services\ChatPackageService::class)->cancelAfterFullRefund($order->chatOffer->package);
            }
            $this->ledger->recordRefund($order, $r);
        });
    }
}
