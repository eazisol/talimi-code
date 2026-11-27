<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\StudentMilestone;
use App\Support\ListCap;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Student milestones — factual learning achievements.
 *
 * Milestones are ONLY created from real events (goal completion, explicit student action).
 * They are NEVER generated from hypothetical or future data. (CM-B7-11, CM-B7-12)
 */
class StudentMilestoneController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = StudentMilestone::where('user_id', $request->user()->id)
            ->orderByDesc('achieved_at');

        $rows = ListCap::apply($query, $request)->get();

        return response()->json(['data' => $rows->map(fn (StudentMilestone $m) => $this->row($m))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'achieved_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $data['achieved_at'] = isset($data['achieved_at'])
            ? CarbonImmutable::parse($data['achieved_at'])->utc()
            : now();

        $milestone = StudentMilestone::create([
            ...$data,
            'user_id' => $request->user()->id,
            'auto_generated' => false,
        ]);

        return response()->json(['milestone' => $this->row($milestone)], 201);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        StudentMilestone::where('user_id', $request->user()->id)->findOrFail($id)->delete();

        return response()->json(['message' => 'Milestone deleted']);
    }

    /** @return array<string, mixed> */
    private function row(StudentMilestone $milestone): array
    {
        $sourceKind = match ($milestone->source_type) {
            \App\Models\StudentGoal::class => 'goal',
            \App\Models\StudentAssignment::class => 'assignment',
            default => null,
        };

        return [
            'id' => $milestone->id,
            'title' => $milestone->title,
            'achieved_at' => $milestone->achieved_at?->toIso8601String(),
            'source_type' => $sourceKind,
            'source_id' => $milestone->source_id,
            'notes' => $milestone->notes,
            'auto_generated' => $milestone->auto_generated,
            'created_at' => $milestone->created_at?->toIso8601String(),
        ];
    }
}
