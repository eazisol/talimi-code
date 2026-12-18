<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ImpersonationLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** QA B-38: the person's own security log. It shows when Talimi support signed in as them, never who the administrator was. */
class SecurityLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $rows = ImpersonationLog::where('user_id', $request->user()->id)
            ->latest('started_at')
            ->limit(50)
            ->get()
            ->map(fn (ImpersonationLog $log) => [
                'id' => $log->id,
                'type' => 'support_access',
                'reason' => $log->reason,
                'started_at' => $log->started_at?->toIso8601String(),
                'ended_at' => $log->ended_at?->toIso8601String(),
            ]);

        return response()->json(['data' => $rows]);
    }
}
