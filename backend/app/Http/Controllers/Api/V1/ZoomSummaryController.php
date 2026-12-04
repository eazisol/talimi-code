<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ZoomMeeting;
use App\Models\ZoomMeetingSummary;
use App\Services\Zoom\ZoomSummaryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** AI meeting summary: provider generates, reviews, edits and shares; the student sees it only while it is shared. */
class ZoomSummaryController extends Controller
{
    public function __construct(private readonly ZoomSummaryService $summaries)
    {
    }

    public function show(Request $request, string $meeting): JsonResponse
    {
        $m = $this->meeting($request, $meeting);

        return response()->json(['data' => $this->present($m, $this->summaries->state($m), $request->user()->id)]);
    }

    public function generate(Request $request, string $meeting): JsonResponse
    {
        $m = $this->meeting($request, $meeting);
        $s = $this->summaries->request($request->user(), $m, $request->boolean('regenerate'));

        return response()->json(['data' => $this->present($m, $s, $request->user()->id)], 202);
    }

    public function update(Request $request, string $meeting): JsonResponse
    {
        $data = $request->validate(['summary_text' => ['required', 'string', 'min:10', 'max:20000']]);
        $m = $this->meeting($request, $meeting);

        return response()->json(['data' => $this->present($m, $this->summaries->edit($request->user(), $m, $data['summary_text']), $request->user()->id)]);
    }

    public function share(Request $request, string $meeting): JsonResponse
    {
        $m = $this->meeting($request, $meeting);

        return response()->json(['data' => $this->present($m, $this->summaries->share($request->user(), $m), $request->user()->id)]);
    }

    public function revoke(Request $request, string $meeting): JsonResponse
    {
        $m = $this->meeting($request, $meeting);

        return response()->json(['data' => $this->present($m, $this->summaries->revoke($request->user(), $m), $request->user()->id)]);
    }

    private function present(ZoomMeeting $m, ZoomMeetingSummary $s, int $userId): array
    {
        $provider = $m->provider_id === $userId;
        $visible = $this->summaries->visibleTo($m, $s, $userId);

        return [
            'meeting_id' => $m->public_id,
            // the student never learns about a summary that was not shared with them
            'status' => $provider ? $s->status : ($visible ? 'ready' : 'none'),
            'stage' => $provider ? $s->stage : null,
            'error_code' => $provider ? $s->error_code : null,
            'summary_text' => $visible ? $s->summary_text : null,
            'edited' => $provider ? $s->edited : null,
            'shared' => $provider ? $s->isShared() : null,
            'generated_at' => $provider ? $s->generated_at?->toIso8601String() : null,
            'can_generate' => $provider && $m->recording_consent === 'granted' && $m->recording_status === 'available',
        ];
    }

    private function meeting(Request $request, string $publicId): ZoomMeeting
    {
        $m = ZoomMeeting::where('public_id', $publicId)->firstOrFail();
        abort_unless($m->includes($request->user()->id), 403);

        return $m;
    }
}
