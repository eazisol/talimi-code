<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\StudentAssignment;
use App\Support\ListCap;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StudentAssignmentController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = StudentAssignment::where('user_id', $request->user()->id)
            ->with('course:id,name')
            ->orderByRaw('due_at is null')
            ->orderBy('due_at');

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        $rows = ListCap::apply($query, $request)->get();

        return response()->json(['data' => $rows->map(fn (StudentAssignment $a) => $this->row($a))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $assignment = StudentAssignment::create([
            ...$data,
            'user_id' => $request->user()->id,
        ]);

        return response()->json(['assignment' => $this->row($assignment->load('course:id,name'))], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $assignment = $this->scoped($request, $id);

        return response()->json(['assignment' => $this->row($assignment->load('course:id,name'))]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $assignment = $this->scoped($request, $id);
        $assignment->update($this->validated($request, partial: true));

        return response()->json(['assignment' => $this->row($assignment->fresh()->load('course:id,name'))]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->scoped($request, $id)->delete();

        return response()->json(['message' => 'Assignment deleted']);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        $data = $request->validate([
            'title' => [$required, 'string', 'max:200'],
            'due_at' => ['nullable', 'date'],
            'course_id' => [
                'nullable',
                'integer',
                Rule::exists('courses', 'id')->where(fn ($q) => $q->where('user_id', $request->user()->id)),
            ],
            'status' => [$partial ? 'sometimes' : 'nullable', Rule::in(StudentAssignment::STATUSES)],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        if (! isset($data['status']) && ! $partial) {
            $data['status'] = 'pending';
        }

        // Store the instant, not the wall-clock text: "…T12:00:00+02:00" is 10:00 UTC.
        if (! empty($data['due_at'])) {
            $data['due_at'] = CarbonImmutable::parse($data['due_at'])->utc();
        }

        if (array_key_exists('course_id', $data) && $data['course_id'] !== null) {
            Course::where('user_id', $request->user()->id)->findOrFail($data['course_id']);
        }

        return $data;
    }

    private function scoped(Request $request, int $id): StudentAssignment
    {
        return StudentAssignment::where('user_id', $request->user()->id)->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private function row(StudentAssignment $assignment): array
    {
        return [
            'id' => $assignment->id,
            'title' => $assignment->title,
            'due_at' => $assignment->due_at?->toIso8601String(),
            'course_id' => $assignment->course_id,
            'course_name' => $assignment->course?->name,
            'status' => $assignment->status,
            'notes' => $assignment->notes,
            'created_at' => $assignment->created_at?->toIso8601String(),
            'updated_at' => $assignment->updated_at?->toIso8601String(),
        ];
    }
}
