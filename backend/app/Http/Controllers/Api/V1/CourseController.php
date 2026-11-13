<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCourseRequest;
use App\Http\Resources\CourseResource;
use Illuminate\Http\JsonResponse;
use App\Support\ListCap;
use Illuminate\Http\Request;

class CourseController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $courses = ListCap::apply(
            $request->user()->courses()->withCount('lectures')->orderBy('name'),
            $request,
        )->get();

        return response()->json([
            'data' => CourseResource::collection($courses),
        ]);
    }

    public function store(StoreCourseRequest $request): JsonResponse
    {
        $course = $request->user()->courses()->create($request->validated());

        return response()->json([
            'message' => 'Course created',
            'course' => new CourseResource($course),
        ], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $course = $request->user()
            ->courses()
            ->withCount('lectures')
            ->findOrFail($id);

        return response()->json([
            'course' => new CourseResource($course),
        ]);
    }

    public function update(StoreCourseRequest $request, int $id): JsonResponse
    {
        $course = $request->user()->courses()->findOrFail($id);
        $course->update($request->validated());

        return response()->json([
            'message' => 'Course updated',
            'course' => new CourseResource($course),
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $course = $request->user()->courses()->findOrFail($id);
        $course->delete();

        return response()->json([
            'message' => 'Course deleted',
        ]);
    }
}
