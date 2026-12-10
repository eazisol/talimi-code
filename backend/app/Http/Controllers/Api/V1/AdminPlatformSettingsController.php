<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Settings\PlatformSettings;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Admin Panel > Platform Settings: every business setting in one place, validated, versioned and audited. */
class AdminPlatformSettingsController extends Controller
{
    public function __construct(private readonly PlatformSettings $settings)
    {
    }

    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->settings->describeAll()]);
    }

    public function update(Request $request, string $key): JsonResponse
    {
        $data = $request->validate([
            'value' => ['present'],
            'reason' => ['nullable', 'string', 'max:500'],
            'confirm' => ['nullable', 'boolean'],
            'effective_at' => ['nullable', 'date'],
        ]);
        $version = $this->settings->set($key, $data['value'], $request->user()->id, $data['reason'] ?? null, (bool) ($data['confirm'] ?? false), isset($data['effective_at']) ? CarbonImmutable::parse($data['effective_at']) : null);

        return response()->json(['data' => ['key' => $key, 'version' => $version]]);
    }

    public function reset(Request $request, string $key): JsonResponse
    {
        $version = $this->settings->reset($key, $request->user()->id, (bool) $request->boolean('confirm'));

        return response()->json(['data' => ['key' => $key, 'version' => $version]]);
    }

    public function rollback(Request $request, string $key): JsonResponse
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1'], 'confirm' => ['nullable', 'boolean']]);
        $version = $this->settings->rollback($key, (int) $data['version'], $request->user()->id, (bool) ($data['confirm'] ?? false));

        return response()->json(['data' => ['key' => $key, 'version' => $version]]);
    }

    public function history(string $key): JsonResponse
    {
        return response()->json(['data' => $this->settings->history($key)]);
    }

    /** Shows what a refund would be under the CURRENT policy for a price. Pure calculation: nothing is refunded or stored. */
    public function refundPreview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'price_minor' => ['required', 'integer', 'min:0', 'max:100000000'],
            'currency' => ['required', \Illuminate\Validation\Rule::in((array) config('billing.currencies'))],
            'reason' => ['required', \Illuminate\Validation\Rule::in(\App\Services\RefundCalculator::REASONS)],
            'days_since_payment' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'unused_share_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);
        $original = \App\Services\CheckoutCalculator::fromConfig()->breakdown((int) $data['price_minor'], $data['currency']);
        $paid = now()->subDays((int) ($data['days_since_payment'] ?? 0));
        $refund = (new \App\Services\RefundCalculator())->quote($original, $data['reason'], $paid, now(), (int) round(((float) ($data['unused_share_percent'] ?? 100)) * 100));

        return response()->json(['data' => ['original' => $original, 'refund' => $refund]]);
    }
}
