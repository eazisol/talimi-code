<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CommissionSetting;
use App\Services\CommissionCalculator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Admin configuration of the commission CALCULATION (percentage or fixed fee). It changes how provider earnings are computed
 * and nothing else: no payment is processed, no gateway is touched. Every change is an append-only audit row.
 * The business rates are a pending client decision, so no value is pre-filled except the pre-existing 15 % default.
 */
class AdminCommissionController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json(['data' => [
            'active' => CommissionCalculator::fromConfig()->describe(),
            'source' => CommissionSetting::active() ? 'admin' : 'default',
            'confirmed_policy' => ['model' => 'percentage', 'percentage_rate' => \App\Support\CommissionPolicy::RATE],
            'differs_from_confirmed_policy' => \App\Support\CommissionPolicy::differs(CommissionCalculator::fromConfig()->describe()),
            'history' => CommissionSetting::query()->with('admin:id,name')->latest('id')->limit(50)->get()->map(fn ($s) => [
                'id' => $s->id, 'model' => $s->model, 'percentage_rate' => $s->percentage_rate, 'fixed_fee_cents' => $s->fixed_fee_cents,
                'currency' => $s->currency, 'note' => $s->note, 'changed_by' => $s->admin?->name, 'created_at' => $s->created_at?->toIso8601String(),
            ]),
        ]]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'model' => ['required', 'in:percentage,fixed'],
            'percentage_rate' => ['nullable', 'numeric', 'min:0', 'max:0.5'], // 0.05 = 5 %; a platform cut above 50 % is rejected as a typo guard
            'fixed_fee_cents' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'currency' => ['nullable', 'string', 'size:3', 'alpha'],
            'note' => ['nullable', 'string', 'max:500'],
            'confirm' => ['accepted'],
        ]);

        $current = CommissionCalculator::fromConfig()->describe();
        if ($data['model'] === 'percentage' && ! isset($data['percentage_rate'])) {
            throw ValidationException::withMessages(['percentage_rate' => 'A percentage rate is required for the percentage model.']);
        }
        if ($data['model'] === 'fixed' && ! isset($data['fixed_fee_cents'])) {
            throw ValidationException::withMessages(['fixed_fee_cents' => 'A fixed fee is required for the fixed model.']);
        }

        $row = CommissionSetting::create([
            'model' => $data['model'],
            'percentage_rate' => $data['percentage_rate'] ?? $current['percentage_rate'],
            'fixed_fee_cents' => $data['fixed_fee_cents'] ?? $current['fixed_fee_cents'],
            'currency' => strtoupper($data['currency'] ?? $current['currency']),
            'note' => $data['note'] ?? null,
            'changed_by' => $request->user()->id,
        ]);

        return response()->json(['data' => ['id' => $row->id, 'active' => CommissionCalculator::fromConfig()->describe()]], 201);
    }
}
