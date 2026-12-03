<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Subscription;
use App\Services\CheckoutCalculator;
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

    /** Stops future renewal. No refund. Idempotent. */
    public function cancel(Request $request): JsonResponse
    {
        $sub = Subscription::where('user_id', $request->user()->id)->where('status', 'active')->with('plan:id,code,name')->latest('id')->first();
        if (! $sub) {
            return response()->json(['message' => 'You have no active subscription.', 'code' => 'NO_SUBSCRIPTION'], 404);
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
            'refund' => false,
        ];
    }
}
