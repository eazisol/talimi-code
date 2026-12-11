<?php

namespace App\Services\Stripe;

use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\ProviderLedgerEntry;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Provider earnings ledger (payout ARCHITECTURE only). Entries are recorded when a session is paid and reversed on a refund.
 * Nothing is transferred: real payouts need Stripe Connect, country eligibility and an owner decision (billing.payouts.enabled stays off).
 * One entry per order+type / refund (entry_key), so webhook replays never double-book.
 */
class ProviderLedger
{
    /** The provider who earns from a session or chat-package order (null for subscriptions). */
    private function providerOf(Order $order): ?int
    {
        return match ($order->kind) {
            'session' => $order->session?->mentor_id ? (int) $order->session->mentor_id : null,
            'chat_package' => $order->chatOffer?->created_by ? (int) $order->chatOffer->created_by : null,
            default => null,
        };
    }

    public function recordPaidSession(Order $order): void
    {
        $providerId = $this->providerOf($order);
        if ($providerId === null) {
            return;
        }
        $availableAt = now()->addDays(max(0, (int) config('billing.payouts.hold_days', 7)));
        $this->put($providerId, $order, 'earning', (int) $order->provider_net_minor, 'order-'.$order->id.'-earning', $availableAt);
        $this->put($providerId, $order, 'commission', -(int) $order->commission_minor, 'order-'.$order->id.'-commission', $availableAt, 'info');
    }

    public function recordRefund(Order $order, OrderRefund $refund): void
    {
        $providerId = $this->providerOf($order);
        if ($providerId === null || $refund->provider_clawback_minor <= 0) {
            return;
        }
        $this->put($providerId, $order, 'refund_clawback', -(int) $refund->provider_clawback_minor, 'refund-'.$refund->id, now());
    }

    private function put(int $providerId, Order $order, string $type, int $amount, string $key, $availableAt, string $status = 'pending'): void
    {
        try {
            ProviderLedgerEntry::create(['provider_id' => $providerId, 'order_id' => $order->id, 'type' => $type, 'amount_minor' => $amount, 'currency' => $order->currency, 'status' => $status, 'available_at' => $availableAt, 'entry_key' => $key]);
        } catch (UniqueConstraintViolationException) {
            // already booked
        }
    }

    /** @return array{pending: int, available: int, paid_out: int, currency: string} for one currency */
    public function balance(int $providerId, string $currency): array
    {
        $rows = ProviderLedgerEntry::where('provider_id', $providerId)->where('currency', $currency)->where('type', '!=', 'commission')->get();
        $available = $rows->filter(fn ($r) => $r->type !== 'payout' && $r->available_at && $r->available_at->isPast())->sum('amount_minor');
        $pending = $rows->filter(fn ($r) => $r->type === 'earning' && $r->available_at && $r->available_at->isFuture())->sum('amount_minor');
        $paid = -$rows->where('type', 'payout')->where('status', '!=', 'failed')->sum('amount_minor'); // pending payouts already reserve the money

        return ['pending' => (int) $pending, 'available' => max(0, (int) $available - $paid), 'paid_out' => (int) $paid, 'currency' => $currency];
    }
}
