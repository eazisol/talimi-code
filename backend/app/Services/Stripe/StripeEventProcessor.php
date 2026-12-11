<?php

namespace App\Services\Stripe;

use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Applies verified Stripe events. Every handler is state-based and idempotent (replays, duplicates and out-of-order
 * deliveries never double-grant, double-book or double-refund). Stripe's amount and currency are compared with the frozen
 * order before anything is granted.
 */
class StripeEventProcessor
{
    public function __construct(private readonly ProviderLedger $ledger, private readonly OrderRefundService $refunds) {}

    /** The environment of the event being handled: an event only ever touches objects of its own environment. */
    private string $mode = 'test';

    /** @param array<string,mixed> $event the sanitised Stripe event: id, type, livemode, data.object */
    public function handle(array $event): string
    {
        $this->mode = ! empty($event['livemode']) ? 'live' : 'test';
        $o = (array) ($event['data']['object'] ?? []);

        return match ((string) $event['type']) {
            'checkout.session.completed', 'checkout.session.async_payment_succeeded' => $this->sessionCompleted($o),
            'checkout.session.async_payment_failed' => $this->orderFailed($this->orderFromSession($o), 'async_payment_failed', 'The payment could not be completed.'),
            'checkout.session.expired' => $this->sessionExpired($o),
            'payment_intent.payment_failed' => $this->paymentFailed($o),
            'invoice.paid' => $this->invoicePaid($o),
            'invoice.payment_failed' => $this->invoiceFailed($o),
            'customer.subscription.updated' => $this->subscriptionUpdated($o),
            'customer.subscription.deleted' => $this->subscriptionDeleted($o),
            'charge.refunded', 'charge.refund.updated', 'refund.updated', 'refund.created' => $this->refundEvent($o, (string) $event['type']),
            'charge.dispute.created' => $this->dispute($o),
            'account.updated' => app(ProviderPayoutService::class)->syncAccount($o, $this->mode) ? 'processed' : 'ignored',
            default => 'ignored',
        };
    }

    private function orderFromSession(array $s): ?Order
    {
        $id = $s['metadata']['order_id'] ?? $s['client_reference_id'] ?? null;
        $order = $id ? Order::find((int) $id) : null;
        $order = $order ?: (isset($s['id']) ? Order::where('stripe_session_id', (string) $s['id'])->first() : null);

        return $this->own($order);
    }

    /** Null unless the order was created in the environment of the current event. */
    private function own(?Order $order): ?Order
    {
        return $order && (string) $order->mode === $this->mode ? $order : null;
    }

    private function sessionCompleted(array $s): string
    {
        $order = $this->orderFromSession($s);
        if (! $order || $order->provider !== 'stripe') {
            return 'ignored';
        }
        $paid = in_array((string) ($s['payment_status'] ?? ''), ['paid', 'no_payment_required'], true);
        if (! $paid) {
            return 'processed'; // delayed method: wait for async_payment_succeeded
        }
        // Never grant when Stripe's figures differ from what Talimi quoted.
        $total = (int) ($s['amount_total'] ?? $order->buyer_total_minor);
        $trial = (string) ($s['payment_status'] ?? '') === 'no_payment_required';
        if (! $trial && ($total !== (int) $order->buyer_total_minor || strtoupper((string) ($s['currency'] ?? $order->currency)) !== $order->currency)) {
            $this->orderFailed($order, 'amount_mismatch', 'The paid amount did not match the order.');
            Log::warning('stripe: amount mismatch, nothing granted', ['order' => $order->id]);

            return 'failed';
        }
        $this->markPaid($order, $s);

        return 'processed';
    }

    public function markPaid(Order $order, array $s): void
    {
        DB::transaction(function () use ($order, $s) {
            $o = Order::whereKey($order->id)->lockForUpdate()->first();
            if (in_array($o->status, ['paid', 'refunded', 'partially_refunded'], true)) {
                return;
            }
            $intent = is_array($s['payment_intent'] ?? null) ? (string) ($s['payment_intent']['id'] ?? '') : (string) ($s['payment_intent'] ?? '');
            $charge = is_array($s['payment_intent'] ?? null) && is_array($s['payment_intent']['latest_charge'] ?? null) ? $s['payment_intent']['latest_charge'] : [];
            $invoice = is_array($s['invoice'] ?? null) ? $s['invoice'] : [];
            $o->update([
                'status' => 'paid', 'paid_at' => now(), 'failure_code' => null, 'failure_message' => null,
                'stripe_payment_intent_id' => $intent ?: $o->stripe_payment_intent_id,
                'stripe_subscription_id' => (string) ($s['subscription'] ?? '') ?: $o->stripe_subscription_id,
                'stripe_invoice_id' => (string) (is_array($s['invoice'] ?? null) ? ($invoice['id'] ?? '') : ($s['invoice'] ?? '')) ?: $o->stripe_invoice_id,
                'stripe_charge_id' => (string) ($charge['id'] ?? '') ?: $o->stripe_charge_id,
                'receipt_url' => $charge['receipt_url'] ?? ($invoice['hosted_invoice_url'] ?? $o->receipt_url),
                'invoice_number' => $o->invoice_number ?: $this->nextInvoiceNumber($o),
            ]);
            if ($o->kind === 'session') {
                if ($o->session) {
                    $o->session->update(['payment_status' => 'paid']);
                }
                $this->ledger->recordPaidSession($o->fresh());
            } elseif ($o->kind === 'chat_package') {
                // a verified payment of an accepted chat offer: the package (if the offer sells messages) becomes active; nothing is counted yet
                if ($o->chatOffer?->package) {
                    app(\App\Services\ChatPackageService::class)->activateAfterStripePayment($o->chatOffer->package, (string) ($o->stripe_payment_intent_id ?: 'order-'.$o->id));
                }
                $this->ledger->recordPaidSession($o->fresh(['chatOffer']));
            } else {
                $this->grantSubscription($o->fresh());
            }
        });
        $this->notify($order->user_id, 'payment_succeeded', 'Payment received', 'Thank you. Your payment was received.', '/profile/settings');
    }

    private function nextInvoiceNumber(Order $o): string
    {
        $prefix = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', (string) config('billing.invoice_prefix', 'TLM')) ?: 'TLM', 0, 8));

        return $prefix.'-'.date('Y').'-'.str_pad((string) $o->id, 6, '0', STR_PAD_LEFT);
    }

    private function grantSubscription(Order $o): void
    {
        $plan = $o->plan;
        $end = null;
        $stripeSubId = $o->stripe_subscription_id;
        if ($stripeSubId) {
            try {
                $sub = StripeApi::fromConfig($o->mode)->retrieveSubscription($stripeSubId);
                $end = isset($sub['current_period_end']) ? now()->setTimestamp((int) $sub['current_period_end']) : null;
            } catch (\Throwable $e) {
                Log::warning('stripe: could not read the subscription period; using the billing interval', ['order' => $o->id]);
            }
        }
        $end ??= $o->billing_interval === 'yearly' ? now()->addYear() : now()->addMonth();
        // a plan switch to a new Stripe subscription replaces any earlier fake/manual active row
        Subscription::where('user_id', $o->user_id)->where('status', 'active')->whereNull('stripe_subscription_id')->update(['status' => 'canceled', 'ends_at' => now()]);
        if (($plan?->audience ?? 'student') === 'provider') {
            // a provider plan: paying activates the provider plan; it is switched off again when the subscription ends
            User::whereKey($o->user_id)->update(['provider_plan_active' => true, 'provider_plan_activated_at' => now()]);
        }
        Subscription::updateOrCreate(['stripe_subscription_id' => $stripeSubId ?: 'order-'.$o->id], [
            'user_id' => $o->user_id, 'plan_id' => $plan?->id ?? $o->plan_id, 'status' => 'active', 'started_at' => now(), 'ends_at' => $end,
            'external_ref' => $o->stripe_session_id, 'stripe_mode' => $o->mode, 'billing_interval' => $o->billing_interval, 'currency' => $o->currency, 'payment_state' => 'ok',
            'cancel_requested_at' => null, 'pending_plan_id' => null, 'pending_change_at' => null, 'pricing_snapshot' => $o->pricing_snapshot, 'buyer_total_minor' => $o->buyer_total_minor,
        ]);
    }

    private function orderFailed(?Order $order, string $code, string $message): string
    {
        if ($order && in_array($order->status, ['pending', 'failed'], true)) {
            $order->update(['status' => 'failed', 'failure_code' => mb_substr($code, 0, 80), 'failure_message' => mb_substr($message, 0, 255)]);
            $this->notify($order->user_id, 'payment_failed', 'Payment failed', 'Your payment did not go through. You can try again.', '/profile/settings');
        }

        return 'processed';
    }

    private function sessionExpired(array $s): string
    {
        $order = $this->orderFromSession($s);
        if ($order && $order->status === 'pending') {
            $order->update(['status' => $order->failure_code ? 'failed' : 'expired']);
        }

        return 'processed';
    }

    private function paymentFailed(array $pi): string
    {
        $order = $this->own(isset($pi['metadata']['order_id']) ? Order::find((int) $pi['metadata']['order_id']) : Order::where('stripe_payment_intent_id', (string) ($pi['id'] ?? ''))->first());
        if ($order && $order->status === 'pending') {
            // The buyer may still retry inside the same Stripe page, so the order stays pending; the reason is kept for support.
            $err = (array) ($pi['last_payment_error'] ?? []);
            $order->update(['failure_code' => mb_substr((string) ($err['decline_code'] ?? $err['code'] ?? 'card_declined'), 0, 80), 'failure_message' => mb_substr((string) ($err['message'] ?? 'The payment was declined.'), 0, 255)]);
        }

        return 'processed';
    }

    private function invoicePaid(array $inv): string
    {
        $subId = (string) ($inv['subscription'] ?? '');
        $sub = $subId ? Subscription::where('stripe_subscription_id', $subId)->where('stripe_mode', $this->mode)->first() : null;
        $invoiceId = (string) ($inv['id'] ?? '');
        if (! $sub || $invoiceId === '') {
            return $subId ? 'processed' : 'ignored'; // first invoice may arrive before the checkout event: grant happens there
        }
        $existing = Order::where('stripe_invoice_id', $invoiceId)->where('mode', $this->mode)->first();
        $reason = (string) ($inv['billing_reason'] ?? '');
        $periodEnd = (int) ($inv['lines']['data'][0]['period']['end'] ?? 0);
        DB::transaction(function () use ($sub, $inv, $invoiceId, $existing, $reason, $periodEnd) {
            $sub = Subscription::whereKey($sub->id)->lockForUpdate()->first();
            if ($periodEnd > 0 && (! $sub->ends_at || now()->setTimestamp($periodEnd)->gt($sub->ends_at))) {
                $sub->ends_at = now()->setTimestamp($periodEnd);
            }
            $sub->payment_state = 'ok';
            if ($reason === 'subscription_cycle' && $sub->pending_plan_id) {
                $sub->plan_id = $sub->pending_plan_id;
                $sub->pending_plan_id = null;
                $sub->pending_change_at = null;
            }
            $sub->save();
            if ($existing) {
                return; // the checkout order already carries this invoice
            }
            $amount = (int) ($inv['amount_paid'] ?? 0);
            $order = Order::create([
                'user_id' => $sub->user_id, 'plan_id' => $sub->plan_id, 'amount_cents' => $amount, 'currency' => strtoupper((string) ($inv['currency'] ?? $sub->currency)), 'status' => 'paid',
                'provider' => 'stripe', 'provider_ref' => $invoiceId, 'kind' => 'subscription', 'billing_interval' => $sub->billing_interval, 'pricing_snapshot' => $sub->pricing_snapshot,
                'buyer_total_minor' => $amount, 'vat_minor' => (int) ($sub->pricing_snapshot['vat_minor'] ?? 0), 'processing_fee_minor' => (int) (($sub->pricing_snapshot['processing_fee_minor'] ?? 0) + ($sub->pricing_snapshot['processing_fee_vat_minor'] ?? 0)),
                'mode' => $this->mode, 'stripe_subscription_id' => $sub->stripe_subscription_id, 'stripe_invoice_id' => $invoiceId,
                'stripe_payment_intent_id' => (string) ($inv['payment_intent'] ?? '') ?: null, 'stripe_charge_id' => (string) ($inv['charge'] ?? '') ?: null,
                'receipt_url' => $inv['hosted_invoice_url'] ?? null, 'paid_at' => now(),
            ]);
            $order->update(['invoice_number' => $this->nextInvoiceNumber($order)]);
        });
        if (! $existing && $reason === 'subscription_cycle') {
            $this->notify($sub->user_id, 'subscription_renewed', 'Subscription renewed', 'Your subscription was renewed.', '/profile/settings');
        }

        return 'processed';
    }

    private function invoiceFailed(array $inv): string
    {
        $sub = ($id = (string) ($inv['subscription'] ?? '')) ? Subscription::where('stripe_subscription_id', $id)->where('stripe_mode', $this->mode)->first() : null;
        if ($sub && $sub->payment_state !== 'past_due') {
            $sub->update(['payment_state' => 'past_due']);
            $this->notify($sub->user_id, 'payment_failed', 'Renewal payment failed', 'We could not charge your card for the renewal. Please update your payment method.', '/profile/settings');
        }

        return 'processed';
    }

    private function subscriptionUpdated(array $s): string
    {
        $sub = Subscription::where('stripe_subscription_id', (string) ($s['id'] ?? ''))->where('stripe_mode', $this->mode)->first();
        if (! $sub) {
            return 'ignored';
        }
        $status = (string) ($s['status'] ?? '');
        $updates = [];
        if (! empty($s['current_period_end'])) {
            $end = now()->setTimestamp((int) $s['current_period_end']);
            if (! $sub->ends_at || $end->gt($sub->ends_at)) {
                $updates['ends_at'] = $end;
            }
        }
        $updates['cancel_requested_at'] = ! empty($s['cancel_at_period_end']) ? ($sub->cancel_requested_at ?? now()) : null;
        $updates['payment_state'] = in_array($status, ['past_due', 'unpaid'], true) ? 'past_due' : 'ok';
        if (in_array($status, ['canceled', 'unpaid', 'incomplete_expired'], true)) {
            $updates['status'] = 'canceled';
        }
        $sub->update($updates);
        if (($updates['status'] ?? null) === 'canceled') {
            $this->endProviderPlan($sub);
        }

        return 'processed';
    }

    /** A provider plan bought through Stripe ends with its subscription (only when the provider has no other active provider plan). */
    private function endProviderPlan(Subscription $sub): void
    {
        if (($sub->plan?->audience ?? 'student') !== 'provider') {
            return;
        }
        $other = Subscription::where('user_id', $sub->user_id)->where('status', 'active')->where('id', '!=', $sub->id)->whereHas('plan', fn ($q) => $q->where('audience', 'provider'))->exists();
        if (! $other) {
            User::whereKey($sub->user_id)->update(['provider_plan_active' => false]);
        }
    }

    private function subscriptionDeleted(array $s): string
    {
        $sub = Subscription::where('stripe_subscription_id', (string) ($s['id'] ?? ''))->where('stripe_mode', $this->mode)->first();
        if ($sub && $sub->status !== 'canceled') {
            $keepUntilEnd = config('billing.access_after_cancel') !== 'immediate' && $sub->ends_at && $sub->ends_at->isFuture() && $sub->cancel_requested_at !== null;
            // access follows the existing "until the paid period ends" rule; the row is closed when the period is over
            $sub->update(['status' => $keepUntilEnd ? 'active' : 'canceled', 'cancel_requested_at' => $sub->cancel_requested_at ?? now(), 'ends_at' => $keepUntilEnd ? $sub->ends_at : now()]);
            if (! $keepUntilEnd) {
                $this->endProviderPlan($sub);
            }
        }

        return 'processed';
    }

    private function refundEvent(array $o, string $type): string
    {
        // charge.refunded carries the charge (payment_intent + refunds list); refund.* carries the refund itself.
        $isCharge = ($o['object'] ?? '') === 'charge';
        $intent = (string) ($isCharge ? ($o['payment_intent'] ?? '') : ($o['payment_intent'] ?? ''));
        $order = $intent ? $this->own(Order::where('stripe_payment_intent_id', $intent)->first()) : null;
        if (! $order) {
            return 'ignored';
        }
        $refundObjects = $isCharge ? (array) ($o['refunds']['data'] ?? []) : [$o];
        foreach ($refundObjects as $r) {
            if (empty($r['id'])) {
                continue;
            }
            $row = OrderRefund::where('stripe_refund_id', (string) $r['id'])->first()
                ?? OrderRefund::create([
                    'order_id' => $order->id, 'amount_minor' => (int) ($r['amount'] ?? 0), 'currency' => strtoupper((string) ($r['currency'] ?? $order->currency)), 'reason' => 'buyer_requested',
                    'status' => 'pending', 'stripe_refund_id' => (string) $r['id'], 'idempotency_key' => 'stripe-'.$r['id'], 'note' => 'Created in the Stripe dashboard',
                    ...$this->splitFor($order, (int) ($r['amount'] ?? 0)),
                ]);
            $status = (string) ($r['status'] ?? 'succeeded');
            if ($status === 'succeeded') {
                $this->refunds->markSucceeded($row);
            } elseif (in_array($status, ['failed', 'canceled'], true) && $row->status === 'pending') {
                $row->update(['status' => $status, 'failure_reason' => mb_substr((string) ($r['failure_reason'] ?? $status), 0, 120)]);
            }
        }

        return 'processed';
    }

    /** @return array{commission_returned_minor: int, provider_clawback_minor: int} */
    private function splitFor(Order $order, int $amount): array
    {
        $q = $this->refunds->quote($order, $amount, 'buyer_requested');

        return ['commission_returned_minor' => $q['commission_returned_minor'], 'provider_clawback_minor' => $q['provider_clawback_minor']];
    }

    private function dispute(array $d): string
    {
        $order = ($pi = (string) ($d['payment_intent'] ?? '')) ? $this->own(Order::where('stripe_payment_intent_id', $pi)->first()) : null;
        if ($order && $order->status === 'paid') {
            $order->update(['status' => 'disputed', 'failure_code' => 'dispute', 'failure_message' => 'The card holder opened a dispute: respond in the Stripe dashboard.']);
        }

        return 'processed';
    }

    private function notify(int $userId, string $type, string $title, string $body, string $url): void
    {
        try {
            app(NotificationService::class)->create(User::find($userId) ?? $userId, $type, $title, $body, $url, [], null, false);
        } catch (\Throwable) {
            // a notification problem never undoes a payment
        }
    }
}
