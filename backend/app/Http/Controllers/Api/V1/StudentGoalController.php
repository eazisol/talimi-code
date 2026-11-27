<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\StudentGoal;
use App\Models\StudentMilestone;
use App\Support\ListCap;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StudentGoalController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = StudentGoal::where('user_id', $request->user()->id)->latest();
        $rows = ListCap::apply($query, $request)->get();

        return response()->json(['data' => $rows->map(fn (StudentGoal $g) => $this->row($g))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $goal = StudentGoal::create([
            ...$data,
            'user_id' => $request->user()->id,
        ]);

        return response()->json(['goal' => $this->row($goal)], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return response()->json(['goal' => $this->row($this->scoped($request, $id))]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $goal = $this->scoped($request, $id);
        $wasCompleted = $goal->target > 0 && $goal->progress >= $goal->target;

        $goal->update($this->validated($request, partial: true));
        $goal->refresh();

        // Auto-generate a milestone the first time a goal reaches its target.
        // "First time" = no existing auto-generated milestone for this goal.
        // CM-B7-12: milestones from real progress only.
        $nowCompleted = $goal->target > 0 && $goal->progress >= $goal->target;
        if (! $wasCompleted && $nowCompleted) {
            $alreadyExists = StudentMilestone::where('user_id', $goal->user_id)
                ->where('source_type', StudentGoal::class)
                ->where('source_id', $goal->id)
                ->where('auto_generated', true)
                ->exists();

            if (! $alreadyExists) {
                StudentMilestone::create([
                    'user_id' => $goal->user_id,
                    'title' => "Goal reached: {$goal->title}",
                    'achieved_at' => now(),
                    'source_type' => StudentGoal::class,
                    'source_id' => $goal->id,
                    'auto_generated' => true,
                ]);
            }
        }

        return response()->json(['goal' => $this->row($goal->fresh())]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->scoped($request, $id)->delete();

        return response()->json(['message' => 'Goal deleted']);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        $data = $request->validate([
            'title' => [$required, 'string', 'max:200'],
            'target' => [$partial ? 'sometimes' : 'nullable', 'integer', 'min:1', 'max:100000'],
            'progress' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'period' => [$partial ? 'sometimes' : 'nullable', Rule::in(StudentGoal::PERIODS)],
        ]);

        if (! isset($data['target']) && ! $partial) {
            $data['target'] = 1;
        }
        if (! isset($data['progress']) && ! $partial) {
            $data['progress'] = 0;
        }
        if (! isset($data['period']) && ! $partial) {
            $data['period'] = 'weekly';
        }

        return $data;
    }

    private function scoped(Request $request, int $id): StudentGoal
    {
        return StudentGoal::where('user_id', $request->user()->id)->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private function row(StudentGoal $goal): array
    {
        return [
            'id' => $goal->id,
            'title' => $goal->title,
            'target' => $goal->target,
            'progress' => $goal->progress,
            'period' => $goal->period,
            'created_at' => $goal->created_at?->toIso8601String(),
            'updated_at' => $goal->updated_at?->toIso8601String(),
        ];
    }
}
