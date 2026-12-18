<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AssistantRecommendationPreference;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The student's own saved matching preferences for assistant recommendations: read, save, opt out, erase. */
class AssistantRecommendationPreferenceController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->shape($request->user()->id)]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'expertise' => ['sometimes', 'nullable', 'string', 'max:80'],
            'language' => ['sometimes', 'nullable', 'string', 'max:40'],
            'available_only' => ['sometimes', 'boolean'],
            'max_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100000'],
            'gender_preference' => ['sometimes', 'nullable', 'in:female,male'],
            'reminder_frequency' => ['sometimes', 'nullable', 'in:off,daily,weekly,monthly'],
            'recommendation_frequency' => ['sometimes', 'nullable', 'in:off,daily,weekly,monthly'],
        ]);
        if (array_key_exists('max_price', $data)) {
            $data['max_price_cents'] = $data['max_price'] === null ? null : (int) round($data['max_price'] * 100);
            unset($data['max_price']);
        }
        AssistantRecommendationPreference::updateOrCreate(['user_id' => $request->user()->id], $data);

        return response()->json(['data' => $this->shape($request->user()->id)]);
    }

    /** Erase the saved preferences entirely (opt-out and reset). */
    public function destroy(Request $request): JsonResponse
    {
        AssistantRecommendationPreference::where('user_id', $request->user()->id)->delete();

        return response()->json(['data' => $this->shape($request->user()->id)]);
    }

    private function shape(int $userId): array
    {
        $p = AssistantRecommendationPreference::where('user_id', $userId)->first();

        return [
            'enabled' => $p?->enabled ?? true,
            'expertise' => $p?->expertise,
            'language' => $p?->language,
            'available_only' => (bool) ($p?->available_only),
            'max_price' => $p?->max_price_cents !== null ? $p->max_price_cents / 100 : null,
            'gender_preference' => $p?->gender_preference,
            'reminder_frequency' => $p?->reminder_frequency,
            'recommendation_frequency' => $p?->recommendation_frequency,
            'sensitive_filters_enabled' => (bool) config('assistant_matching.sensitive_filters_enabled', false),
            'saved' => $p !== null,
        ];
    }
}
