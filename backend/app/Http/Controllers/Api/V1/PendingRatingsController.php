<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\MentorSession;
use App\Models\SessionReview;
use App\Models\StudentRating;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Post-meeting rating prompt (two-way): completed meetings the current user has not rated yet.
 * A student is asked to rate the provider; a provider is asked to rate the student. Each side sees only their own list.
 */
class PendingRatingsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $asStudent = MentorSession::where('student_id', $user->id)->where('status', 'completed')
            ->whereNotIn('id', SessionReview::where('student_id', $user->id)->pluck('mentor_session_id'))
            ->with('mentorProfile:id,slug,profession')->latest('completed_at')->limit(20)->get()
            ->map(fn ($s) => ['session_id' => $s->id, 'role' => 'student', 'rate' => 'provider', 'counterpart' => $s->mentorProfile?->slug, 'completed_at' => $s->completed_at?->toIso8601String()]);

        $asProvider = MentorSession::where('mentor_id', $user->id)->where('status', 'completed')
            ->whereNotIn('id', StudentRating::where('provider_user_id', $user->id)->pluck('mentor_session_id'))
            ->latest('completed_at')->limit(20)->get()
            ->map(fn ($s) => ['session_id' => $s->id, 'role' => 'provider', 'rate' => 'student', 'counterpart' => null, 'completed_at' => $s->completed_at?->toIso8601String()]);

        return response()->json(['data' => $asStudent->concat($asProvider)->values()]);
    }
}
