<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\SupportReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminSupportReportController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $query = SupportReport::query()->with('user')->latest('id');

        if ($status = $request->query('status')) {
            abort_unless(in_array($status, SupportReport::STATUSES, true), 422, 'Invalid status.');
            $query->where('status', $status);
        }

        $reports = $query->limit(min(300, (int) $request->query('limit', 200)))->get();

        return response()->json([
            'data' => $reports->map(fn (SupportReport $r) => $this->row($r))->values(),
            'stats' => [
                'open' => SupportReport::where('status', 'open')->count(),
                'in_progress' => SupportReport::where('status', 'in_progress')->count(),
                'resolved' => SupportReport::where('status', 'resolved')->count(),
            ],
        ]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin($request);

        $data = $request->validate([
            'status' => ['sometimes', Rule::in(SupportReport::STATUSES)],
            'admin_note' => ['nullable', 'string', 'max:4000'],
        ]);

        $report = SupportReport::with('user')->findOrFail($id);
        $report->update($data);

        return response()->json(['message' => 'Report updated', 'report' => $this->row($report->fresh('user'))]);
    }

    public function screenshot(Request $request, int $id): StreamedResponse
    {
        $this->authorizeAdmin($request);

        $report = SupportReport::findOrFail($id);

        abort_unless(
            $report->screenshot_path && Storage::disk('private')->exists($report->screenshot_path),
            404,
        );

        return Storage::disk('private')->response($report->screenshot_path);
    }

    private function row(SupportReport $r): array
    {
        return [
            'id' => $r->id,
            'user' => $r->user ? ['id' => $r->user->id, 'name' => $r->user->name, 'email' => $r->user->email, 'role' => $r->user->role] : null,
            'description' => $r->description,
            'page' => $r->page,
            'has_screenshot' => (bool) $r->screenshot_path,
            'user_agent' => $r->user_agent,
            'status' => $r->status,
            'admin_note' => $r->admin_note,
            'created_at' => $r->created_at,
        ];
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()?->role === 'admin', 403, 'Admin access required.');
    }
}
