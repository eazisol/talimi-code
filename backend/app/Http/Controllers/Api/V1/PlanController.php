<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\PlanResource;
use App\Models\Plan;
use Illuminate\Http\JsonResponse;

class PlanController extends Controller
{
    public function index(): JsonResponse
    {
        $plans = Plan::public()->orderBy('sort_order')->orderBy('price_cents')->get();

        return response()->json([
            'data' => PlanResource::collection($plans),
        ]);
    }
}
