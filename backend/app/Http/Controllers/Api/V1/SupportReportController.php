<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\SupportReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SupportReportController extends Controller
{
    /** Files a problem report from the in-app assistant. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'description' => ['required', 'string', 'min:10', 'max:4000'],
            'page' => ['nullable', 'string', 'max:500'],
            'screenshot' => ['nullable', 'image', 'max:4096'],
        ]);

        $path = null;
        if ($request->hasFile('screenshot')) {
            $path = $request->file('screenshot')->store('support-reports', 'private');
        }

        $report = SupportReport::create([
            'user_id' => $request->user()->id,
            'description' => trim($data['description']),
            'page' => $data['page'] ?? null,
            'screenshot_path' => $path,
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 500),
            'status' => 'open',
        ]);

        return response()->json([
            'message' => 'Thanks, your report was sent to the Talimi team.',
            'report' => ['id' => $report->id, 'status' => $report->status],
        ], 201);
    }
}
