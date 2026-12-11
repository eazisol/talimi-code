<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\PlanResource;
use App\Models\Plan;
use Illuminate\Http\JsonResponse;

class PlanController extends Controller
{
    public function index(\Illuminate\Http\Request $request): JsonResponse
    {
        // Student plans by default; provider plans are listed only when asked for explicitly (they never appear on the student pricing page)
        $audience = $request->query('audience') === 'provider' ? 'provider' : 'student';
        $plans = Plan::public()->where('audience', $audience)->orderBy('sort_order')->orderBy('price_cents')->get();

        return response()->json([
            'data' => PlanResource::collection($plans),
        ]);
    }
}
