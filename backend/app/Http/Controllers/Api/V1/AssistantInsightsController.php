<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AssistantRecommendationPreference;
use App\Models\UserAssistantPreference;
use App\Services\AssistantInsights;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AssistantInsightsController extends Controller
{
    public function show(Request $request, AssistantInsights $insights): JsonResponse
    {
        $user = $request->user();
        $prefs = UserAssistantPreference::where('user_id', $user->id)->first() ?? UserAssistantPreference::defaultsFor($user);
        $saved = AssistantRecommendationPreference::where('user_id', $user->id)->first();
        $filters = $request->validate([
            'expertise' => ['nullable', 'string', 'max:80'],
            'language' => ['nullable', 'string', 'max:40'],
            'available_only' => ['nullable', 'boolean'],
        ]);

        return response()->json(['data' => $insights->forStudent(
            $user,
            $prefs->personalContextActive(),
            $prefs->wellbeingActive(), // platform flag + preference + recorded consent, same gate as the chat assistant
            $filters,
            $saved,
        )]);
    }

    /** The student accepted or dismissed a suggestion type; dismissed types are paused for a while. */
    public function feedback(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:study_plan,break,wellbeing_tips,provider'],
            'action' => ['required', 'in:accepted,dismissed'],
        ]);
        DB::table('assistant_suggestion_feedback')->insert([
            'user_id' => $request->user()->id, 'suggestion_type' => $data['type'], 'action' => $data['action'],
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return response()->json(['data' => ['recorded' => true]], 201);
    }
}
