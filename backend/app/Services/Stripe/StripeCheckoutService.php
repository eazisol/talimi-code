<?php

namespace App\Services\Stripe;

use App\Models\ChatOffer;
use App\Models\MentorSession;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\CheckoutCalculator;
use App\Services\PaymentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Starts Stripe Checkout for a subscription or a provider session. Amounts come ONLY from the existing CheckoutCalculator
 * (VAT, processing fee, commission, rounding) and are frozen in the order's pricing_snapshot; the browser never sends a price.
 */
class StripeCheckoutService
{
    public function __construct(private readonly PaymentService $payments) {}

    public function ready(): bool
    {
        return StripeEnvironment::active() !== null;
    }

    /** The environment new payments use (test when nothing is ready). */
    public function mode(): string
    {
        return StripeEnvironment::active() ?? StripeEnvironment::selected();
    }

    /** @return array<int,string> */
    public function intervals(): array
    {
        return array_values(array_intersect(['monthly', 'yearly'], (array) config('billing.stripe.intervals', ['monthly', 'yearly'])));
    }

    /** Plan price for an interval/currency in minor units, or null when the plan is not priced for it. */
    public function planPriceMinor(User $user, Plan $plan, string $interval, string $currency): ?int
    {
        $key = $interval === 'yearly' ? 'year' : 'month';
        $prices = (array) ($plan->prices ?? []);
        $base = isset($prices[$currency][$key]) ? (int) $prices[$currency][$key] : null;
        $monthly = isset($prices[$currency]['month']) ? (int) $prices[$currency]['month'] : ($currency === 'USD' && (int) $plan->price_cents > 0 ? (int) $plan->price_cents : null);
        if ($base === null && $monthly !== null) {
            $base = $key === 'month' ? $monthly : (int) round($monthly * 12 * (1 - max(0, min(90, (float) $plan->annual_discount_percent)) / 100));
        }
        if ($base === null || $base <= 0) {
            return null;
        }
        $discount = max(0.0, min(90.0, (float) $plan->verified_student_discount_percent));
        if ($user->role === 'student' && $user->isVerifiedStudent()) {
            if ($discount > 0) {
                $base = (int) round($base * (1 - $discount / 100));
            } elseif ($currency === 'USD' && $key === 'month' && $plan->verified_price_cents !== null) {
                $base = (int) $plan->verified_price_cents;
            }
        }

        return max(0, $base);
    }

    /** Student plans are bought by students, provider plans by providers (never the other way round). */
    public function planAllowedFor(User $user, Plan $plan): bool
    {
        $provider = $user->role === 'mentor';
        if (($plan->audience ?: 'student') === 'provider') {
            return $provider && (bool) config('billing.stripe.provider_plans', true);
        }

        return ! $provider;
    }

    public function startSubscription(User $user, Plan $plan, string $interval, string $currency): Order
    {
        if (! $this->planAllowedFor($user, $plan)) {
            throw new StripeApiException('This plan is not available for your account type.', 422, 'plan_not_for_you');
        }
        if (! in_array($interval, $this->intervals(), true)) {
            throw new StripeApiException('This billing period is not offered.', 422, 'interval_unavailable');
        }
        if (! in_array($currency, (array) config('billing.currencies', ['USD', 'ILS']), true)) {
            throw new StripeApiException('This currency is not offered.', 422, 'currency_unavailable');
        }
        $price = $this->planPriceMinor($user, $plan, $interval, $currency);
        if ($price === null || $price <= 0) {
            throw new StripeApiException('This plan has no price in '.$currency.' for that period.', 422, 'price_not_set');
        }
        $existing = Subscription::where('user_id', $user->id)->where('status', 'active')->whereNotNull('stripe_subscription_id')->exists();
        if ($existing) {
            throw new StripeApiException('You already have an active subscription. Change or cancel it from Billing.', 409, 'already_subscribed');
        }
        $breakdown = CheckoutCalculator::fromConfig()->breakdown($price, $currency);
        $order = Order::create([
            'user_id' => $user->id, 'plan_id' => $plan->id, 'amount_cents' => $breakdown['buyer_total_minor'], 'currency' => $currency, 'status' => 'pending',
            'provider' => 'stripe', 'kind' => 'subscription', 'billing_interval' => $interval, 'pricing_snapshot' => $breakdown,
            'buyer_total_minor' => $breakdown['buyer_total_minor'], 'vat_minor' => $breakdown['vat_minor'],
            'processing_fee_minor' => $breakdown['processing_fee_minor'] + $breakdown['processing_fee_vat_minor'],
            'commission_minor' => 0, 'provider_net_minor' => 0, 'mode' => $this->mode(),
        ]);

        return $this->createSession($order, $user, $plan->name.' — '.($interval === 'yearly' ? 'annual' : 'monthly'), $plan);
    }

    public function startSession(User $student, MentorSession $session): Order
    {
        if (! (bool) config('billing.stripe.session_payments', true)) {
            throw new StripeApiException('Paying for sessions is switched off.', 403, 'session_payments_off');
        }
        if ((int) $session->student_id !== (int) $student->id || (int) $session->price_cents <= 0 || $session->payment_status === 'paid' || in_array($session->status, ['cancelled', 'canceled', 'declined', 'completed'], true)) {
            throw new StripeApiException('This session cannot be paid.', 422, 'session_not_payable');
        }
        $currency = (string) config('billing.stripe.session_currency', 'USD');
        $breakdown = CheckoutCalculator::fromConfig()->breakdown((int) $session->price_cents, $currency);
        $order = Order::create([
            'user_id' => $student->id, 'plan_id' => null, 'amount_cents' => $breakdown['buyer_total_minor'], 'currency' => $currency, 'status' => 'pending',
            'provider' => 'stripe', 'kind' => 'session', 'session_id' => $session->id, 'pricing_snapshot' => $breakdown,
            'buyer_total_minor' => $breakdown['buyer_total_minor'], 'vat_minor' => $breakdown['vat_minor'],
            'processing_fee_minor' => $breakdown['processing_fee_minor'] + $breakdown['processing_fee_vat_minor'],
            'commission_minor' => $breakdown['platform_commission_minor'], 'provider_net_minor' => $breakdown['provider_net_minor'], 'mode' => $this->mode(),
        ]);

        return $this->createSession($order, $student, 'Session: '.mb_substr((string) ($session->topic ?: 'Talimi session'), 0, 80));
    }

    /** A student pays an ACCEPTED payment offer (a chat message package or an additional-payment request). Amount = the provider's amount, frozen. */
    public function startChatOffer(User $student, ChatOffer $offer): Order
    {
        if (! (bool) config('billing.stripe.chat_packages', true)) {
            throw new StripeApiException('Paying chat offers online is switched off.', 403, 'chat_payments_off');
        }
        if ((int) $offer->recipient_id !== (int) $student->id || $offer->kind !== ChatOffer::KIND_PAYMENT || $offer->status !== ChatOffer::ACCEPTED || (int) $offer->price_cents <= 0) {
            throw new StripeApiException('This offer cannot be paid.', 422, 'offer_not_payable');
        }
        if (Order::where('chat_offer_id', $offer->id)->whereIn('status', ['paid', 'partially_refunded', 'refunded', 'disputed'])->exists()) {
            throw new StripeApiException('This offer has already been paid.', 409, 'offer_already_paid');
        }
        $currency = $offer->currency ?: (string) config('billing.stripe.session_currency', 'USD');
        $breakdown = CheckoutCalculator::fromConfig()->breakdown((int) $offer->price_cents, $currency);
        $order = Order::create([
            'user_id' => $student->id, 'plan_id' => null, 'amount_cents' => $breakdown['buyer_total_minor'], 'currency' => $currency, 'status' => 'pending',
            'provider' => 'stripe', 'kind' => 'chat_package', 'chat_offer_id' => $offer->id, 'pricing_snapshot' => $breakdown,
            'buyer_total_minor' => $breakdown['buyer_total_minor'], 'vat_minor' => $breakdown['vat_minor'],
            'processing_fee_minor' => $breakdown['processing_fee_minor'] + $breakdown['processing_fee_vat_minor'],
            'commission_minor' => $breakdown['platform_commission_minor'], 'provider_net_minor' => $breakdown['provider_net_minor'], 'mode' => $this->mode(),
        ]);

        return $this->createSession($order, $student, 'Chat: '.mb_substr((string) ($offer->title ?: 'Additional payment'), 0, 80));
    }

    /** A fresh attempt for a failed, expired or canceled order, using the SAME frozen amounts. */
    public function retry(Order $old): Order
    {
        if (! in_array($old->status, ['failed', 'expired', 'canceled'], true) || $old->provider !== 'stripe') {
            throw new StripeApiException('Only a failed, expired or canceled payment can be retried.', 409, 'not_retryable');
        }
        $user = $old->user;
        if ($old->kind === 'chat_package') {
            if (! $old->chatOffer) {
                throw new StripeApiException('This offer no longer exists.', 404, 'offer_missing');
            }
            $new = $this->startChatOffer($user, $old->chatOffer);
        } elseif ($old->kind === 'session') {
            $session = $old->session;
            if (! $session) {
                throw new StripeApiException('This session no longer exists.', 404, 'session_missing');
            }
            $new = $this->startSession($user, $session);
        } else {
            $new = $this->startSubscription($user, $old->plan, (string) ($old->billing_interval ?: 'monthly'), $old->currency);
        }
        Order::whereKey($new->id)->update(['retry_of' => (string) $old->id]); // not $new->update(): the transient checkout_url attribute is not a column
        $new->syncOriginal();
        $new->retry_of = (string) $old->id;
        $new->syncOriginalAttribute('retry_of');

        return $new;
    }

    private function createSession(Order $order, User $user, string $name, ?Plan $plan = null): Order
    {
        $api = StripeApi::fromConfig((string) $order->mode);
        $front = rtrim((string) config('app.frontend_url'), '/');
        $expiry = max(30, min(1440, (int) config('billing.stripe.checkout_expiry_minutes', 60)));
        $recurring = $order->kind === 'subscription' ? ['recurring' => ['interval' => $order->billing_interval === 'yearly' ? 'year' : 'month']] : [];
        $params = [
            'mode' => $order->kind === 'subscription' ? 'subscription' : 'payment',
            'client_reference_id' => (string) $order->id,
            'customer' => $this->customerId($api, $user, (string) $order->mode),
            'success_url' => $front.'/checkout?status=success&order='.$order->id,
            'cancel_url' => $front.'/checkout?status=canceled&order='.$order->id,
            'expires_at' => now()->addMinutes($expiry)->getTimestamp(),
            'metadata' => ['order_id' => (string) $order->id, 'kind' => $order->kind],
            'line_items' => [[
                'quantity' => 1,
                'price_data' => ['currency' => strtolower($order->currency), 'unit_amount' => (int) $order->buyer_total_minor, 'product_data' => ['name' => mb_substr($name, 0, 120), 'description' => 'Includes VAT and payment fees']] + $recurring,
            ]],
        ];
        if ($order->kind === 'subscription') {
            $params['subscription_data'] = ['metadata' => ['order_id' => (string) $order->id]];
            if ($plan && (int) $plan->trial_days > 0) {
                $params['subscription_data']['trial_period_days'] = (int) $plan->trial_days;
                if (! $plan->trial_requires_card) {
                    $params['payment_method_collection'] = 'if_required';
                }
            }
        } else {
            $params['payment_intent_data'] = ['metadata' => ['order_id' => (string) $order->id]];
        }
        if (($d = trim((string) config('services.stripe.statement_descriptor', ''))) !== '' && $order->kind === 'session') {
            $params['payment_intent_data']['statement_descriptor'] = mb_substr($d, 0, 22);
        }
        try {
            $s = $api->createCheckoutSession($params, 'order-'.$order->id.'-session');
        } catch (StripeApiException $e) {
            $order->update(['status' => 'failed', 'failure_code' => mb_substr($e->stripeCode ?: 'stripe_error', 0, 80), 'failure_message' => mb_substr($e->reason ?: $e->getMessage(), 0, 255)]);
            throw $e;
        }
        $order->update(['stripe_session_id' => (string) $s['id'], 'provider_ref' => (string) $s['id'], 'expires_at' => now()->addMinutes($expiry)]);
        $order->setAttribute('checkout_url', (string) ($s['url'] ?? ''));

        return $order;
    }

    /** Test and live customers are stored separately: a customer id never crosses environments. */
    private function customerId(StripeApi $api, User $user, string $mode): string
    {
        $column = $mode === 'live' ? 'stripe_customer_id_live' : 'stripe_customer_id';

        return DB::transaction(function () use ($api, $user, $mode, $column) {
            $fresh = User::whereKey($user->id)->lockForUpdate()->first();
            if ($fresh->{$column}) {
                return (string) $fresh->{$column};
            }
            $c = $api->createCustomer((string) $fresh->email, (string) $fresh->name, ['talimi_user_id' => (string) $fresh->id], 'customer-user-'.$fresh->id.'-'.Str::lower($mode));
            $fresh->forceFill([$column => (string) $c['id']])->save();

            return (string) $c['id'];
        });
    }
}
