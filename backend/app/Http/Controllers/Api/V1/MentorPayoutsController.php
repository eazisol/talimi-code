<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ProviderLedgerEntry;
use App\Models\ProviderPayoutAccount;
use App\Services\Stripe\ProviderLedger;
use App\Services\Stripe\ProviderPayoutService;
use App\Services\Stripe\StripeApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** A provider's own earnings ledger and payout status. Never another provider's. Payouts are off until the owner approves Stripe Connect. */
class MentorPayoutsController extends Controller
{
    public function show(Request $request, ProviderLedger $ledger): JsonResponse
    {
        $id = $request->user()->id;
        $entries = ProviderLedgerEntry::where('provider_id', $id)->where('type', '!=', 'commission')->latest('id')->limit(100)->get();
        $currencies = $entries->pluck('currency')->unique()->values();

        return response()->json(['data' => [
            'payouts_enabled' => (bool) config('billing.payouts.enabled'),
            'hold_days' => (int) config('billing.payouts.hold_days'),
            'account_status' => ProviderPayoutAccount::where('user_id', $id)->value('status') ?? 'not_started',
            'balances' => $currencies->map(fn ($c) => $ledger->balance($id, $c))->values(),
            'entries' => $entries->map(fn ($e) => ['id' => $e->id, 'type' => $e->type, 'amount_minor' => $e->amount_minor, 'currency' => $e->currency, 'available_at' => $e->available_at?->toIso8601String(), 'created_at' => $e->created_at?->toIso8601String()])->values(),
        ]]);
    }

    /** Start Stripe Connect onboarding for the signed-in provider. Refused (409) while payouts are disabled. */
    public function onboarding(Request $request, ProviderPayoutService $payouts): JsonResponse
    {
        $blockers = $payouts->blockers();
        if ($blockers !== []) {
            return response()->json(['message' => 'Provider payouts are not enabled.', 'blockers' => $blockers], 409);
        }
        try {
            return response()->json(['data' => $payouts->onboardingLink($request->user())]);
        } catch (StripeApiException) {
            return response()->json(['message' => 'Stripe could not start the payout setup.'], 502);
        }
    }
}
