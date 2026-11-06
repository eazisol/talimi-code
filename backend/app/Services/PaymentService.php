<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Support\Str;

class PaymentService
{
    /**
     * Fake payments grant plans without charging, so they are opt-in
     * (services.payments.fake, default false) and refused outright in
     * production even if the flag is set.
     */
    public function fakePaymentsEnabled(): bool
    {
        if (app()->environment('production')) {
            return false;
        }

        return (bool) config('services.payments.fake', false);
    }

    /**
     * Whether any payment method can currently complete a checkout.
     * No real PSP is integrated yet, so this is fake mode only.
     */
    public function paymentsAvailable(): bool
    {
        return $this->fakePaymentsEnabled();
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

        if ($this->fakePaymentsEnabled()) {
            $order->update([
                'provider' => 'fake',
                'provider_ref' => 'fake_' . Str::uuid(),
            ]);
        }

        return $order;
    }

    public function confirmPayment(Order $order): bool
    {
        if ($this->fakePaymentsEnabled()) {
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
