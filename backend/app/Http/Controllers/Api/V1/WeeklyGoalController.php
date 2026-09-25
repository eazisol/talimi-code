<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\WeeklyGoal;
use App\Services\StudyActivityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WeeklyGoalController extends Controller
{
    /** Sets the study target for the current week. Later weeks inherit it. */
    public function update(Request $request, StudyActivityService $activity): JsonResponse
    {
        $data = $request->validate([
            'target_minutes' => ['required', 'integer', 'min:'.WeeklyGoal::MIN_MINUTES, 'max:'.WeeklyGoal::MAX_MINUTES],
        ]);

        $user = $request->user();

        $goal = WeeklyGoal::updateOrCreate(
            ['user_id' => $user->id, 'week_start' => WeeklyGoal::weekStart()->toDateString()],
            ['target_minutes' => $data['target_minutes']],
        );

        return response()->json([
            'message' => 'Weekly goal updated',
            'weekly_goal' => [
                'completed_minutes' => intdiv($activity->weekSeconds($user), 60),
                'target_minutes' => $goal->target_minutes,
            ],
        ]);
    }
}
