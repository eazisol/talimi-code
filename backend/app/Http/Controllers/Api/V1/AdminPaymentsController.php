<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\ProviderLedgerEntry;
use App\Models\ProviderPayoutAccount;
use App\Models\Subscription;
use App\Services\Stripe\OrderPresenter;
use App\Services\Stripe\OrderRefundService;
use App\Services\Stripe\StripeApiException;
use App\Services\Stripe\StripeCheckoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Admin transaction management, refunds, reporting and the payout-eligibility view. Routes are inside the `admin` middleware group. */
class AdminPaymentsController extends Controller
{
    public function __construct(private readonly OrderRefundService $refunds) {}

    public function show(int $id): JsonResponse
    {
        $order = Order::with(['user', 'plan', 'session.mentor', 'refunds'])->findOrFail($id);

        return response()->json(['data' => OrderPresenter::present($order, true) + ['refund_quote' => $order->status === 'paid' || $order->status === 'partially_refunded' ? $this->refunds->quote($order, null, 'buyer_requested') : null]]);
    }

    public function refund(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'amount_minor' => ['nullable', 'integer', 'min:1'], 'reason' => ['required', 'in:provider_cancelled,buyer_requested,session_completed,chat_package'],
            'note' => ['nullable', 'string', 'max:255'], 'cancel_subscription' => ['sometimes', 'boolean'], 'confirm' => ['required', 'accepted'],
        ]);
        $order = Order::with(['session', 'plan'])->findOrFail($id);
        try {
            $refund = $this->refunds->refund($order, $request->user(), $data['amount_minor'] ?? null, $data['reason'], $data['note'] ?? null, (bool) ($data['cancel_subscription'] ?? false));
        } catch (StripeApiException $e) {
            $status = in_array($e->status, [409, 422], true) ? $e->status : 502;

            return response()->json(['message' => $status === 502 ? 'Stripe could not process the refund. Nothing was refunded.' : $e->getMessage(), 'code' => strtoupper($e->stripeCode ?: 'PAYMENT_PROVIDER_ERROR')], $status);
        }

        return response()->json(['data' => ['refund' => ['id' => $refund->id, 'status' => $refund->status, 'amount_minor' => $refund->amount_minor], 'order' => OrderPresenter::present($order->fresh(['user', 'plan', 'session.mentor', 'refunds']), true)]]);
    }

    /** @return array<string,mixed> */
    public function report(Request $request): JsonResponse
    {
        $q = $this->filtered($request);
        $paid = (clone $q)->whereIn('status', ['paid', 'partially_refunded', 'refunded', 'disputed'])->get();
        // TEST and LIVE money is never added together: one row per environment and currency
        $byCurrency = $paid->groupBy(fn ($o) => ($o->mode ?: 'test').'|'.$o->currency)->map(fn ($rows, $k) => [
            'mode' => explode('|', $k)[0], 'currency' => explode('|', $k)[1], 'orders' => $rows->count(), 'gross_minor' => (int) $rows->sum('buyer_total_minor'), 'refunded_minor' => (int) $rows->sum('refunded_minor'),
            'net_minor' => (int) ($rows->sum('buyer_total_minor') - $rows->sum('refunded_minor')), 'vat_minor' => (int) $rows->sum('vat_minor'), 'processing_fee_minor' => (int) $rows->sum('processing_fee_minor'),
            'commission_minor' => (int) $rows->sum('commission_minor'), 'provider_net_minor' => (int) $rows->sum('provider_net_minor'),
        ])->values();
        $statuses = (clone $q)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');
        $byMode = (clone $q)->selectRaw('mode, count(*) as n')->groupBy('mode')->pluck('n', 'mode');

        return response()->json(['data' => [
            'by_currency' => $byCurrency, 'by_status' => $statuses, 'by_mode' => $byMode,
            'subscriptions' => ['by_mode' => Subscription::where('status', 'active')->whereNotNull('stripe_subscription_id')->selectRaw('stripe_mode, count(*) as n')->groupBy('stripe_mode')->pluck('n', 'stripe_mode'), 'active' => Subscription::where('status', 'active')->whereNotNull('stripe_subscription_id')->count(), 'past_due' => Subscription::where('payment_state', 'past_due')->count(), 'cancel_requested' => Subscription::where('status', 'active')->whereNotNull('cancel_requested_at')->count()],
            'refunds' => ['count' => OrderRefund::where('status', 'succeeded')->count(), 'pending' => OrderRefund::where('status', 'pending')->count()],
            'mode' => app(StripeCheckoutService::class)->ready() ? app(StripeCheckoutService::class)->mode() : null,
            'selected_mode' => \App\Services\Stripe\StripeEnvironment::selected(), 'live_blockers' => \App\Services\Stripe\StripeEnvironment::liveBlockers(),
        ]]);
    }

    public function export(Request $request): StreamedResponse
    {
        $rows = $this->filtered($request)->with(['user', 'plan'])->latest('id')->limit(5000)->get();

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['id', 'invoice', 'date', 'buyer_email', 'kind', 'item', 'currency', 'total_minor', 'vat_minor', 'processing_fee_minor', 'commission_minor', 'provider_net_minor', 'refunded_minor', 'status', 'mode', 'stripe_payment_intent']);
            foreach ($rows as $o) {
                // a cell starting with = + - @ would be run as a formula by a spreadsheet: prefix it
                $safe = fn ($v) => is_string($v) && $v !== '' && in_array($v[0], ['=', '+', '-', '@'], true) ? "'".$v : $v;
                fputcsv($out, [$o->id, $o->invoice_number, $o->created_at?->toDateTimeString(), $safe($o->user?->email), $o->kind, $safe($o->plan?->name ?? ('session #'.$o->session_id)), $o->currency, (int) ($o->buyer_total_minor ?? $o->amount_cents), $o->vat_minor, $o->processing_fee_minor, $o->commission_minor, $o->provider_net_minor, $o->refunded_minor, $o->status, $o->mode, $o->stripe_payment_intent_id]);
            }
            fclose($out);
        }, 'talimi-transactions-'.date('Ymd').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Provider ledger totals and the Stripe Connect readiness checklist. Real payouts are OFF. */
    public function payouts(): JsonResponse
    {
        $ledger = ProviderLedgerEntry::selectRaw('provider_id, currency, type, sum(amount_minor) as total')->groupBy('provider_id', 'currency', 'type')->get()->groupBy('provider_id');
        $names = \App\Models\User::whereIn('id', $ledger->keys())->pluck('name', 'id');
        $providers = $ledger->map(function ($rows, $pid) use ($names) {
            $by = $rows->groupBy('currency')->map(fn ($r, $cur) => ['currency' => $cur, 'earned_minor' => (int) $r->where('type', 'earning')->sum('total'), 'clawback_minor' => (int) $r->where('type', 'refund_clawback')->sum('total'), 'paid_out_minor' => -(int) $r->where('type', 'payout')->sum('total')])->values();

            return ['provider_id' => (int) $pid, 'name' => $names[$pid] ?? '—', 'balances' => $by, 'connect' => ProviderPayoutAccount::where('user_id', $pid)->value('status') ?? 'not_started'];
        })->values();

        $stripeReady = app(StripeCheckoutService::class)->ready();

        return response()->json(['data' => [
            'payouts_enabled' => (bool) config('billing.payouts.enabled'), 'hold_days' => (int) config('billing.payouts.hold_days'),
            'providers' => $providers,
            'eligibility' => [
                ['key' => 'stripe_test_configured', 'ok' => $stripeReady, 'text' => 'Stripe is configured in Admin > Integrations (test mode).'],
                ['key' => 'platform_account_country', 'ok' => null, 'text' => 'The Talimi Stripe account must be created in a country Stripe supports for business accounts. Israel is not on Stripe\'s general list: the owner must confirm the legal entity country with Stripe.', 'owner_action' => true],
                ['key' => 'connect_enabled', 'ok' => null, 'text' => 'Stripe Connect must be enabled for the platform account and the recipients\' countries must be supported (confirm with Stripe).', 'owner_action' => true],
                ['key' => 'business_verification', 'ok' => null, 'text' => 'Stripe business verification (KYC) and a settlement bank account must be completed before any live payment.', 'owner_action' => true],
                ['key' => 'ils_settlement', 'ok' => null, 'text' => 'Charging in ILS and paying providers in ILS depends on the Stripe account country and settlement currencies.', 'owner_action' => true],
                ['key' => 'provider_agreement', 'ok' => null, 'text' => 'Provider terms for payouts, tax reporting and the hold period need a client decision.', 'owner_action' => true],
                ['key' => 'owner_approval', 'ok' => (bool) config('billing.payouts.enabled'), 'text' => 'Owner approval to switch on payouts (Platform Settings > Pay providers automatically).'],
            ],
        ]]);
    }

    private function filtered(Request $request)
    {
        $q = Order::query()->where('provider', 'stripe');
        foreach (['status', 'kind', 'currency', 'mode'] as $f) {
            if ($v = $request->query($f)) {
                $q->where($f, $v);
            }
        }
        if ($from = $request->query('from')) {
            $q->whereDate('created_at', '>=', $from);
        }
        if ($to = $request->query('to')) {
            $q->whereDate('created_at', '<=', $to);
        }

        return $q;
    }
}
