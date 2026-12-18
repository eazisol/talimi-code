<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\CollegeResource;
use App\Http\Resources\MajorResource;
use App\Models\College;
use App\Models\Major;
use Illuminate\Http\JsonResponse;

class CollegeController extends Controller
{
    public function index(): JsonResponse
    {
        $colleges = College::active()->with('majors')->orderBy('sort_order')->orderBy('name')->get();

        return response()->json([
            'data' => CollegeResource::collection($colleges),
        ]);
    }

    public function majors(int $id): JsonResponse
    {
        $college = College::active()->findOrFail($id);
        $majors = $college->majors()->orderBy('name')->get();

        return response()->json([
            'data' => MajorResource::collection($majors),
        ]);
    }

    public function majorsList(): JsonResponse
    {
        $majors = Major::orderBy('name')->get();

        return response()->json([
            'data' => MajorResource::collection($majors),
        ]);
    }
}
