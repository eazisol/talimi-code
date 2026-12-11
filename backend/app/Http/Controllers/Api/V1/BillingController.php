<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\CheckoutCalculator;
use App\Services\Stripe\OrderPresenter;
use App\Services\Stripe\StripeApi;
use App\Services\Stripe\StripeEnvironment;
use App\Services\Stripe\StripeApiException;
use App\Services\Stripe\StripeCheckoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Price breakdown preview and subscription cancellation. Charges nothing; no gateway is called. */
class BillingController extends Controller
{
    /** Public preview: price in minor units + currency (USD|ILS) -> VAT, processing fee (buyer), total, commission. No FX conversion. */
    public function quote(Request $request): JsonResponse
    {
        $data = $request->validate(['price_minor' => ['required', 'integer', 'min:0', 'max:100000000'], 'currency' => ['required', 'in:USD,ILS']]);

        return response()->json(['data' => CheckoutCalculator::fromConfig()->breakdown((int) $data['price_minor'], $data['currency'])]);
    }

    public function subscription(Request $request): JsonResponse
    {
        $sub = Subscription::where('user_id', $request->user()->id)->where('status', 'active')->with('plan:id,code,name')->latest('id')->first();

        return response()->json(['data' => $sub ? $this->present($sub) : null]);
    }

    /** What the checkout page may offer: only reads settings, never a secret. */
    public function options(StripeCheckoutService $stripe): JsonResponse
    {
        return response()->json(['data' => [
            'stripe_ready' => $stripe->ready(), 'mode' => $stripe->ready() ? $stripe->mode() : null,
            'intervals' => $stripe->intervals(), 'currencies' => array_values((array) config('billing.currencies', ['USD', 'ILS'])),
            'default_currency' => (string) config('billing.default_currency', 'ILS'),
        ]]);
    }

    /** Exactly what checkout will charge this buyer for a plan, period and currency (same code path as checkout). */
    public function planQuote(Request $request, StripeCheckoutService $stripe): JsonResponse
    {
        $d = $request->validate(['plan_id' => ['required', 'exists:plans,id'], 'interval' => ['required', 'in:monthly,yearly'], 'currency' => ['required', 'in:USD,ILS']]);
        $plan = Plan::public()->find($d['plan_id']);
        if ($plan && ! $stripe->planAllowedFor($request->user(), $plan)) {
            return response()->json(['message' => 'This plan is not available for your account type.', 'code' => 'PLAN_NOT_FOR_YOU'], 422);
        }
        $price = $plan ? $stripe->planPriceMinor($request->user(), $plan, $d['interval'], $d['currency']) : null;
        if (! $price) {
            return response()->json(['message' => 'This plan has no price for that period and currency.', 'code' => 'PRICE_NOT_SET'], 422);
        }

        return response()->json(['data' => CheckoutCalculator::fromConfig()->breakdown($price, $d['currency']) + ['trial_days' => (int) $plan->trial_days]]);
    }

    /** The buyer's own payments, newest first, with receipt links. Never another person's. */
    public function history(Request $request): JsonResponse
    {
        $orders = Order::where('user_id', $request->user()->id)->where('provider', 'stripe')->with(['plan', 'session'])->latest('id')->paginate(min(50, (int) $request->query('per_page', 20)));

        return response()->json(['data' => collect($orders->items())->map(fn (Order $o) => OrderPresenter::present($o))->values(), 'meta' => ['total' => $orders->total(), 'page' => $orders->currentPage(), 'last_page' => $orders->lastPage()]]);
    }

    /** A printable invoice for one of the buyer's PAID orders. */
    public function invoice(Request $request, int $id): JsonResponse
    {
        $order = Order::where('user_id', $request->user()->id)->whereIn('status', ['paid', 'partially_refunded', 'refunded'])->with(['plan', 'session', 'user', 'refunds'])->findOrFail($id);
        $data = OrderPresenter::present($order);
        $data['buyer'] = ['name' => $order->user->name, 'email' => $order->user->email];
        $data['seller'] = ['name' => (string) config('app.name', 'Talimi')];
        $data['refunds'] = $order->refunds->where('status', 'succeeded')->map(fn ($r) => ['amount_minor' => $r->amount_minor, 'created_at' => $r->created_at?->toIso8601String()])->values();

        return response()->json(['data' => $data]);
    }

    /** Stripe's own page to update the card or see invoices. */
    public function portal(Request $request, StripeCheckoutService $stripe): JsonResponse
    {
        $user = $request->user();
        // the portal belongs to the environment the buyer's subscription (or latest payment) was created in
        $mode = (string) (Subscription::where('user_id', $user->id)->whereNotNull('stripe_mode')->latest('id')->value('stripe_mode') ?: $stripe->mode());
        $customer = $mode === 'live' ? $user->stripe_customer_id_live : $user->stripe_customer_id;
        if (! StripeEnvironment::canManage($mode) || ! $customer) {
            return response()->json(['message' => 'No billing profile yet.', 'code' => 'NO_BILLING_PROFILE'], 404);
        }
        try {
            $p = StripeApi::fromConfig($mode)->createPortalSession((string) $customer, rtrim((string) config('app.frontend_url'), '/').'/profile/settings');
        } catch (StripeApiException) {
            return response()->json(['message' => 'The billing page could not be opened. Please try again.', 'code' => 'PAYMENT_PROVIDER_ERROR'], 502);
        }

        return response()->json(['data' => ['url' => (string) $p['url']]]);
    }

    /**
     * Upgrade or downgrade a Stripe subscription. Price comes from the plan and the SAME calculator as checkout. The new price starts
     * at the next renewal (no refund, no proration) unless the administrator chose to prorate upgrades; an immediate downgrade
     * never refunds. Stripe is changed first; the local plan only moves when Stripe accepted.
     */
    public function change(Request $request, StripeCheckoutService $stripe): JsonResponse
    {
        $data = $request->validate(['plan_id' => ['required', 'exists:plans,id']]);
        $user = $request->user();
        $sub = Subscription::where('user_id', $user->id)->where('status', 'active')->whereNotNull('stripe_subscription_id')->latest('id')->first();
        $new = Plan::public()->find($data['plan_id']);
        if ($new && ! $stripe->planAllowedFor($user, $new)) {
            return response()->json(['message' => 'This plan is not available for your account type.', 'code' => 'PLAN_NOT_FOR_YOU'], 422);
        }
        if (! $sub || ! $new || ! StripeEnvironment::canManage((string) ($sub->stripe_mode ?: 'test'))) {
            return response()->json(['message' => 'There is no subscription to change.', 'code' => 'NO_SUBSCRIPTION'], 404);
        }
        $interval = $sub->billing_interval ?: 'monthly';
        $currency = $sub->currency ?: (string) config('billing.default_currency', 'ILS');
        if ((int) $new->id === (int) ($sub->pending_plan_id ?? $sub->plan_id)) {
            return response()->json(['message' => 'You are already on this plan.', 'code' => 'SAME_PLAN'], 409);
        }
        $price = $stripe->planPriceMinor($user, $new, $interval, $currency);
        if (! $price) {
            return response()->json(['message' => 'This plan has no price for your billing period.', 'code' => 'PRICE_NOT_SET'], 422);
        }
        $breakdown = CheckoutCalculator::fromConfig()->breakdown($price, $currency);
        $upgrade = (int) $breakdown['buyer_total_minor'] > (int) ($sub->buyer_total_minor ?? 0);
        $proration = $upgrade ? (string) config('billing.stripe.upgrade_proration', 'create_prorations') : 'none';
        $immediate = $upgrade ? $proration === 'create_prorations' : config('billing.stripe.downgrade_timing') === 'immediate';
        $api = StripeApi::fromConfig((string) ($sub->stripe_mode ?: 'test')); // the subscription keeps its own environment
        try {
            $stripeSub = $api->retrieveSubscription((string) $sub->stripe_subscription_id);
            $item = $stripeSub['items']['data'][0] ?? null;
            if (! $item) {
                throw new StripeApiException('The subscription has no item.', 422, 'no_item');
            }
            $product = $api->request('POST', 'products', ['name' => mb_substr($new->name.' — '.($interval === 'yearly' ? 'annual' : 'monthly'), 0, 120)], 'chg-product-'.$sub->id.'-'.$new->id.'-'.date('YmdH'))->json('id');
            $api->updateSubscription((string) $sub->stripe_subscription_id, [
                'items' => [['id' => $item['id'], 'price_data' => ['currency' => strtolower($currency), 'product' => $product, 'unit_amount' => (int) $breakdown['buyer_total_minor'], 'recurring' => ['interval' => $interval === 'yearly' ? 'year' : 'month']]]],
                'proration_behavior' => $proration, 'payment_behavior' => 'error_if_incomplete', 'cancel_at_period_end' => 'false',
            ], 'chg-'.$sub->id.'-'.$new->id.'-'.($upgrade ? 'u' : 'd').'-'.date('YmdHi'));
        } catch (StripeApiException $e) {
            return response()->json(['message' => $e->stripeCode === 'card_declined' ? 'Your card was declined. The plan was not changed.' : 'The plan could not be changed. Nothing was charged.', 'code' => strtoupper($e->stripeCode ?: 'PAYMENT_PROVIDER_ERROR')], $e->status === 402 ? 402 : 502);
        }
        $sub->update($immediate
            ? ['plan_id' => $new->id, 'pending_plan_id' => null, 'pending_change_at' => null, 'pricing_snapshot' => $breakdown, 'buyer_total_minor' => $breakdown['buyer_total_minor'], 'cancel_requested_at' => null]
            : ['pending_plan_id' => $new->id, 'pending_change_at' => $sub->ends_at, 'pricing_snapshot' => $breakdown, 'buyer_total_minor' => $breakdown['buyer_total_minor'], 'cancel_requested_at' => null]);

        return response()->json(['data' => $this->present($sub->fresh('plan')) + ['change' => $upgrade ? 'upgrade' : 'downgrade', 'effective' => $immediate ? 'now' : 'next_renewal', 'refund' => false]]);
    }

    /** Stops future renewal. No refund. Idempotent. */
    public function cancel(Request $request): JsonResponse
    {
        $sub = Subscription::where('user_id', $request->user()->id)->where('status', 'active')->with('plan:id,code,name')->latest('id')->first();
        if (! $sub) {
            return response()->json(['message' => 'You have no active subscription.', 'code' => 'NO_SUBSCRIPTION'], 404);
        }
        if ($sub->cancel_requested_at === null && $sub->stripe_subscription_id && StripeEnvironment::canManage((string) ($sub->stripe_mode ?: 'test'))) {
            try { // stop the renewal at Stripe first; the paid period stays unless the administrator chose "immediately"
                StripeApi::fromConfig((string) ($sub->stripe_mode ?: 'test'))->updateSubscription((string) $sub->stripe_subscription_id, ['cancel_at_period_end' => 'true'], 'cancel-'.$sub->id);
            } catch (StripeApiException) {
                return response()->json(['message' => 'The subscription could not be cancelled right now. Please try again.', 'code' => 'PAYMENT_PROVIDER_ERROR'], 502);
            }
        }
        if ($sub->cancel_requested_at === null) {
            $immediate = config('billing.access_after_cancel') === 'immediate';
            $sub->update(['cancel_requested_at' => now()] + ($immediate ? ['status' => 'canceled', 'ends_at' => now()] : []));
        }

        return response()->json(['data' => $this->present($sub->fresh('plan'))]);
    }

    private function present(Subscription $s): array
    {
        return [
            'id' => $s->id, 'plan' => $s->plan?->name, 'plan_code' => $s->plan?->code, 'status' => $s->status,
            'renews' => $s->cancel_requested_at === null && $s->status === 'active',
            'cancel_requested_at' => $s->cancel_requested_at?->toIso8601String(), 'access_until' => $s->ends_at?->toIso8601String(),
            'refund' => false, 'billing_interval' => $s->billing_interval, 'currency' => $s->currency, 'payment_state' => $s->payment_state,
            'amount_minor' => $s->buyer_total_minor, 'pending_plan' => $s->pending_plan_id ? Plan::find($s->pending_plan_id)?->name : null, 'pending_change_at' => $s->pending_change_at?->toIso8601String(),
        ];
    }
}
