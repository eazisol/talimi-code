<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Flashcard;
use App\Models\MentorSession;
use App\Models\Summary;
use App\Models\WeeklyGoal;
use App\Services\StudyActivityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __construct(private readonly StudyActivityService $activity) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $plan = $user->currentPlan();
        $usage = $user->getCurrentUsage();

        $flashcardsCount = Flashcard::whereHas('deck', fn ($q) => $q->where('user_id', $user->id))->count();
        $summariesCount = $user->lectures()->whereHas('summary')->count();
        $quizzesCount = $user->quizzes()->count();

        $stats = [
            'courses_count' => $user->courses()->count(),
            'lectures_count' => $user->lectures()->count(),
            'summaries_count' => $summariesCount,
            'flashcards_count' => $flashcardsCount,
        ];

        $recentSummaries = Summary::query()
            ->whereHas('lecture', fn ($q) => $q->where('user_id', $user->id))
            ->with('lecture.course')
            ->latest('id')
            ->limit(5)
            ->get()
            ->map(fn (Summary $summary) => [
                'id' => $summary->id,
                'title' => $summary->title,
                'created_at' => $summary->created_at,
                'course' => $summary->lecture?->course
                    ? ['id' => $summary->lecture->course->id, 'name' => $summary->lecture->course->name]
                    : null,
            ])
            ->values();

        $courses = $user->courses()
            ->withCount(['lectures as summaries_count' => fn ($q) => $q->whereHas('summary'), 'lectures'])
            ->orderBy('name')
            ->get()
            ->map(fn ($course) => [
                'id' => $course->id,
                'name' => $course->name,
                'color' => $course->color,
                'summaries_count' => (int) $course->summaries_count,
                'lectures_count' => (int) $course->lectures_count,
            ])
            ->values();

        $goal = WeeklyGoal::currentFor($user);
        $weekMinutes = intdiv($this->activity->weekSeconds($user), 60);
        $streak = $this->activity->streakStats($user);

        // What is waiting for the student right now.
        $flashcardsDue = Flashcard::whereHas('deck', fn ($q) => $q->where('user_id', $user->id))
            ->where(fn ($q) => $q->whereNull('due_at')->orWhere('due_at', '<=', now()))
            ->count();
        $upcomingSessions = MentorSession::query()
            ->where(fn ($q) => $q->where('student_id', $user->id)->orWhere('mentor_id', $user->id))
            ->whereIn('status', ['pending', 'upcoming'])
            ->where('scheduled_at', '>=', now())
            ->count();

        return response()->json([
            'user' => $user->load(['college', 'major']),
            'usage' => $usage,
            'plan' => $plan,
            'stats' => $stats,
            'greeting_name' => trim(explode(' ', trim((string) $user->name))[0] ?? '') ?: $user->name,
            'streak' => $streak['current'],
            'streak_longest' => $streak['longest'],
            'last_active_date' => $streak['last_active_date'],
            'week_days' => $this->activity->weekDays($user),
            'study_minutes' => $weekMinutes,
            'weekly_goal' => $goal
                ? ['completed_minutes' => $weekMinutes, 'target_minutes' => $goal->target_minutes]
                : null,
            'counts' => [
                'summaries' => $summariesCount,
                'flashcards' => $flashcardsCount,
                'flashcards_due' => $flashcardsDue,
                'quizzes' => $quizzesCount,
                'upcoming_sessions' => $upcomingSessions,
            ],
            'recent_summaries' => $recentSummaries,
            'courses' => $courses,
        ]);
    }
}
