<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\StudentAssignment;
use App\Models\StudentExam;
use App\Models\StudentGoal;
use App\Models\StudentMilestone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Student progress panel — upcoming exams and real prep progress.
 *
 * CM-B7-11: returns ONLY real, completed data. No fabrication, no projections.
 * - upcoming_exams: exams with exam_at in the future, ordered soonest-first (max 5).
 * - For each exam with a course_id: prep assignments are assignments in the same course
 *   with due_at <= exam_at (i.e., due before the exam). `done` count is the real
 *   completed tasks from the student's own planner.
 * - goal_summary: aggregate of real goal progress values from student_goals.
 * - recent_milestones: last 5 milestones actually recorded (auto or manual).
 */
class StudentProgressController extends Controller
{
    private const EXAM_PREVIEW_LIMIT = 5;

    private const MILESTONE_PREVIEW_LIMIT = 5;

    public function show(Request $request): JsonResponse
    {
        $userId = $request->user()->id;

        return response()->json([
            'upcoming_exams' => $this->upcomingExams($userId),
            'goal_summary' => $this->goalSummary($userId),
            'goals' => $this->goals($userId),
            'recent_milestones' => $this->recentMilestones($userId),
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    private function upcomingExams(int $userId): array
    {
        $exams = StudentExam::where('user_id', $userId)
            ->where('exam_at', '>', now())
            ->where('status', 'upcoming')
            ->orderBy('exam_at')
            ->limit(self::EXAM_PREVIEW_LIMIT)
            ->get();

        return $exams->map(function (StudentExam $exam) use ($userId) {
            $daysUntil = (int) now()->diffInDays($exam->exam_at, false);
            $prepDone = 0;
            $prepTotal = 0;

            // Prep progress: assignments in the same course due before this exam.
            // Only meaningful when both the exam and the assignments share a course.
            if ($exam->course_id !== null) {
                $prepQuery = StudentAssignment::where('user_id', $userId)
                    ->where('course_id', $exam->course_id)
                    ->where(fn ($q) => $q->whereNull('due_at')->orWhere('due_at', '<=', $exam->exam_at))
                    ->whereNotIn('status', ['cancelled']);

                $prepTotal = (clone $prepQuery)->count();
                $prepDone = (clone $prepQuery)->where('status', 'done')->count();
            }

            return [
                'id' => $exam->id,
                'title' => $exam->title,
                'exam_at' => $exam->exam_at->toIso8601String(),
                'course_id' => $exam->course_id,
                'days_until' => max(0, $daysUntil),
                'prep_assignments_done' => $prepDone,
                'prep_assignments_total' => $prepTotal,
            ];
        })->all();
    }

    /** @return array<string, int> */
    private function goalSummary(int $userId): array
    {
        // Pull only real data from the database — no projection or guessing.
        $goals = StudentGoal::where('user_id', $userId)->get();
        $total = $goals->count();
        $completed = $goals->filter(fn ($g) => $g->progress >= $g->target && $g->target > 0)->count();

        return [
            'total' => $total,
            'completed' => $completed,
            'in_progress' => $total - $completed,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function goals(int $userId): array
    {
        $goals = StudentGoal::where('user_id', $userId)->latest()->get();

        return $goals->map(function (StudentGoal $g) {
            $pct = $g->target > 0 ? min(100, (int) round($g->progress / $g->target * 100)) : 0;

            return [
                'id' => $g->id,
                'title' => $g->title,
                'progress' => $g->progress,
                'target' => $g->target,
                'period' => $g->period,
                'pct' => $pct,
                'completed' => $g->progress >= $g->target && $g->target > 0,
            ];
        })->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function recentMilestones(int $userId): array
    {
        return StudentMilestone::where('user_id', $userId)
            ->orderByDesc('achieved_at')
            ->limit(self::MILESTONE_PREVIEW_LIMIT)
            ->get()
            ->map(fn (StudentMilestone $m) => [
                'id' => $m->id,
                'title' => $m->title,
                'achieved_at' => $m->achieved_at?->toIso8601String(),
                'auto_generated' => $m->auto_generated,
            ])->all();
    }
}
