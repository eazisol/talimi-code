<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\UserAssistantPreference;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Batch 9 — owner-scoped assistant privacy / wellbeing preference toggles (G5 + G6 scaffold).
 */
class AssistantPreferenceController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $prefs = $this->prefsFor($request);

        return response()->json(['preferences' => $this->row($prefs)]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'personal_context_enabled' => ['sometimes', 'boolean'],
            'reminders_enabled' => ['sometimes', 'boolean'],
            'wellbeing_suggestions_enabled' => ['sometimes', 'boolean'],
        ]);

        $prefs = $this->prefsFor($request);

        if (array_key_exists('personal_context_enabled', $data)) {
            $prefs->personal_context_enabled = (bool) $data['personal_context_enabled'];
        }

        if (array_key_exists('reminders_enabled', $data)) {
            $prefs->reminders_enabled = (bool) $data['reminders_enabled'];
        }

        // Turning wellbeing off clears consent; turning on alone is not enough — use consent endpoint.
        if (array_key_exists('wellbeing_suggestions_enabled', $data)) {
            $enabled = (bool) $data['wellbeing_suggestions_enabled'];
            if (! $enabled) {
                $prefs->wellbeing_suggestions_enabled = false;
                $prefs->wellbeing_consented_at = null;
            } elseif ($prefs->wellbeing_consented_at !== null) {
                $prefs->wellbeing_suggestions_enabled = true;
            }
        }

        $prefs->user_id = $request->user()->id;
        $prefs->save();

        return response()->json(['preferences' => $this->row($prefs->fresh())]);
    }

    /**
     * G6 scaffold: records consent timestamp and enables suggestions only when the
     * platform flag ASSISTANT_WELLBEING_ENABLED is on (still soft tips only in chat).
     */
    public function consentWellbeing(Request $request): JsonResponse
    {
        $data = $request->validate([
            'consented' => ['required', 'boolean'],
        ]);

        $prefs = $this->prefsFor($request);
        $prefs->user_id = $request->user()->id;

        if ($data['consented']) {
            $prefs->wellbeing_suggestions_enabled = true;
            $prefs->wellbeing_consented_at = now();
        } else {
            $prefs->wellbeing_suggestions_enabled = false;
            $prefs->wellbeing_consented_at = null;
        }

        $prefs->save();

        return response()->json(['preferences' => $this->row($prefs->fresh())]);
    }

    private function prefsFor(Request $request): UserAssistantPreference
    {
        return UserAssistantPreference::firstOrNew(
            ['user_id' => $request->user()->id],
            [
                'personal_context_enabled' => true,
                'reminders_enabled' => true,
                'wellbeing_suggestions_enabled' => false,
                'wellbeing_consented_at' => null,
            ],
        );
    }

    /** @return array<string, mixed> */
    private function row(UserAssistantPreference $prefs): array
    {
        return [
            'personal_context_enabled' => (bool) $prefs->personal_context_enabled,
            'reminders_enabled' => (bool) ($prefs->reminders_enabled ?? true),
            'wellbeing_suggestions_enabled' => (bool) $prefs->wellbeing_suggestions_enabled,
            'wellbeing_consented_at' => $prefs->wellbeing_consented_at?->toIso8601String(),
            'wellbeing_platform_enabled' => (bool) config('services.assistant.wellbeing_enabled', false),
            'personal_context_platform_enabled' => (bool) config('services.assistant.personal_context', true),
            'wellbeing_active' => $prefs->wellbeingActive(),
        ];
    }
}
