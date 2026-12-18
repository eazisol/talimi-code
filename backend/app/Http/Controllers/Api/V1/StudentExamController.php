<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\StudentExam;
use App\Support\ListCap;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Student exams / tests CRUD.
 * CM-B7-10 (link reminders to exams), CM-B7-11 (progress panel).
 */
class StudentExamController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = StudentExam::where('user_id', $request->user()->id)
            ->orderBy('exam_at');

        if ($request->boolean('upcoming_only')) {
            $query->where('exam_at', '>', now())->where('status', 'upcoming');
        }

        $rows = ListCap::apply($query, $request)->get();

        return response()->json(['data' => $rows->map(fn (StudentExam $e) => $this->row($e, $request))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $exam = StudentExam::create([...$data, 'user_id' => $request->user()->id]);

        return response()->json(['exam' => $this->row($exam, $request)], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return response()->json(['exam' => $this->row($this->scoped($request, $id), $request)]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $exam = $this->scoped($request, $id);
        $exam->update($this->validated($request, partial: true));

        return response()->json(['exam' => $this->row($exam->fresh(), $request)]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->scoped($request, $id)->delete();

        return response()->json(['message' => 'Exam deleted']);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        $data = $request->validate([
            'title' => [$required, 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:2000'],
            'exam_at' => [$required, 'date'],
            'course_id' => ['nullable', 'integer'],
            'status' => [$partial ? 'sometimes' : 'nullable', Rule::in(StudentExam::STATUSES)],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        if (! empty($data['exam_at'])) {
            $data['exam_at'] = CarbonImmutable::parse($data['exam_at'])->utc();
        }

        // Verify the course belongs to this user (if supplied).
        if (! empty($data['course_id'])) {
            $exists = Course::where('user_id', $request->user()->id)->whereKey($data['course_id'])->exists();
            if (! $exists) {
                $data['course_id'] = null;
            }
        }

        if (! $partial && ! isset($data['status'])) {
            $data['status'] = 'upcoming';
        }

        return $data;
    }

    private function scoped(Request $request, int $id): StudentExam
    {
        return StudentExam::where('user_id', $request->user()->id)->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private function row(StudentExam $exam, Request $request): array
    {
        $courseName = null;
        if ($exam->course_id) {
            $course = Course::where('user_id', $request->user()->id)->find($exam->course_id);
            $courseName = $course?->name;
        }

        return [
            'id' => $exam->id,
            'title' => $exam->title,
            'description' => $exam->description,
            'exam_at' => $exam->exam_at?->toIso8601String(),
            'course_id' => $exam->course_id,
            'course_name' => $courseName,
            'status' => $exam->status,
            'notes' => $exam->notes,
            'created_at' => $exam->created_at?->toIso8601String(),
            'updated_at' => $exam->updated_at?->toIso8601String(),
        ];
    }
}
