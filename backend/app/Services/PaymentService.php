<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Support\Str;

class PaymentService
{
    private bool $fakePayments;

    public function __construct()
    {
        $this->fakePayments = config('services.payments.fake', env('PAYMENTS_FAKE', true));
    }

    public function createCheckoutSession(User $user, Plan $plan): Order
    {
        $order = Order::create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'amount_cents' => $this->effectivePriceCents($user, $plan),
            'currency' => 'USD',
            'status' => 'pending',
        ]);

        if ($this->fakePayments) {
            $order->update([
                'provider' => 'fake',
                'provider_ref' => 'fake_' . Str::uuid(),
            ]);
        }

        return $order;
    }

    public function confirmPayment(Order $order): bool
    {
        if ($this->fakePayments) {
            $order->update(['status' => 'paid']);

            // Create subscription
            $plan = $order->plan;
            $interval = $plan->interval ?? 'monthly';

            $subscription = Subscription::create([
                'user_id' => $order->user_id,
                'plan_id' => $order->plan_id,
                'status' => 'active',
                'started_at' => now(),
                'ends_at' => $this->calculateEndDate($interval),
                'external_ref' => $order->provider_ref,
            ]);

            return true;
        }

        return false;
    }

    /** Verified students pay the discounted price on plans that offer one. */
    public function effectivePriceCents(User $user, Plan $plan): int
    {
        if ($plan->verified_price_cents !== null && $user->role === 'student' && $user->isVerifiedStudent()) {
            return (int) $plan->verified_price_cents;
        }

        return (int) $plan->price_cents;
    }

    private function calculateEndDate(string $interval): \Carbon\Carbon
    {
        return match($interval) {
            'yearly' => now()->addYear(),
            'monthly' => now()->addMonth(),
            'weekly' => now()->addWeek(),
            default => now()->addMonth(),
        };
    }

    public function cancelSubscription(Subscription $subscription): bool
    {
        $subscription->update(['status' => 'canceled']);
        return true;
    }
}
