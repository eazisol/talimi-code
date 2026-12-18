<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\ConversationMessageResource;
use App\Http\Resources\ZoomMeetingResource;
use App\Models\Conversation;
use App\Models\MentorSession;
use App\Models\ZoomMeeting;
use App\Services\Zoom\ZoomMeetingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Chat video meetings. Participants only; the join and host links are returned by dedicated endpoints and never cached. */
class ZoomMeetingController extends Controller
{
    public function __construct(private readonly ZoomMeetingService $meetings)
    {
    }

    /** Whether the video button can be used, and which of the provider's bookings may get a meeting. */
    public function options(Request $request, int $conversationId): JsonResponse
    {
        $conversation = $this->conversation($request, $conversationId);
        $user = $request->user();
        $sessions = [];
        if ($conversation->mentor_id === $user->id) {
            $sessions = MentorSession::where('mentor_id', $user->id)->where('student_id', $conversation->student_id)->where('status', 'upcoming')
                ->where('scheduled_at', '>=', now()->subMinutes(30))->orderBy('scheduled_at')->limit(30)->get()
                ->filter(fn ($s) => ! ZoomMeeting::where('mentor_session_id', $s->id)->whereIn('status', ZoomMeeting::LIVE)->exists())
                ->map(fn ($s) => ['id' => $s->id, 'scheduled_at' => $s->scheduled_at->toIso8601String(), 'duration_minutes' => $s->duration_minutes, 'topic' => $s->topic, 'timezone' => $s->timezone])->values();
        }

        return response()->json(['data' => [
            'available' => ZoomMeetingService::ready(),
            'role' => $conversation->mentor_id === $user->id ? 'provider' : 'student',
            'max_duration_minutes' => (int) config('services.zoom.max_duration_minutes', 60),
            'sessions' => $sessions,
            'message' => ZoomMeetingService::ready() ? null : 'Video meetings are not available yet: Zoom has not been configured by the administrator.',
        ]]);
    }

    public function index(Request $request, int $conversationId): JsonResponse
    {
        $conversation = $this->conversation($request, $conversationId);
        $rows = ZoomMeeting::where('conversation_id', $conversation->id)->with(['provider', 'student'])->orderByDesc('id')->limit(50)->get();

        return response()->json(['data' => ZoomMeetingResource::collection($rows)]);
    }

    public function store(Request $request, int $conversationId): JsonResponse
    {
        $conversation = $this->conversation($request, $conversationId);
        $user = $request->user();
        $data = $request->validate([
            'mode' => ['nullable', 'in:instant,scheduled,request'],
            'scheduled_at' => ['nullable', 'date'],
            'duration_minutes' => ['nullable', 'integer', 'min:15', 'max:240'],
            'topic' => ['nullable', 'string', 'max:160'],
            'session_id' => ['nullable', 'integer'],
            'timezone' => ['nullable', 'string', 'max:64'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
        ]);

        $result = $conversation->student_id === $user->id
            ? $this->meetings->request($user, $conversation, $data)
            : $this->meetings->create($user, $conversation, $data);

        return $this->respond($result, $result['duplicate'] ? 200 : 201);
    }

    public function show(Request $request, string $meeting): JsonResponse
    {
        $row = $this->meeting($request, $meeting);

        return response()->json(['data' => (new ZoomMeetingResource($row->load(['provider', 'student'])))->resolve()]);
    }

    public function approve(Request $request, string $meeting): JsonResponse
    {
        $data = $request->validate([
            'mode' => ['nullable', 'in:instant,scheduled'], 'scheduled_at' => ['nullable', 'date'], 'duration_minutes' => ['nullable', 'integer', 'min:15', 'max:240'],
            'topic' => ['nullable', 'string', 'max:160'], 'timezone' => ['nullable', 'string', 'max:64'],
        ]);

        return $this->respond($this->meetings->approve($request->user(), $this->meeting($request, $meeting), $data), 200);
    }

    public function decline(Request $request, string $meeting): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:300']]);
        $row = $this->meetings->decline($request->user(), $this->meeting($request, $meeting), $data['reason'] ?? null);

        return response()->json(['data' => (new ZoomMeetingResource($row))->resolve()]);
    }

    public function reschedule(Request $request, string $meeting): JsonResponse
    {
        $data = $request->validate(['scheduled_at' => ['required', 'date'], 'duration_minutes' => ['nullable', 'integer', 'min:15', 'max:240']]);
        $row = $this->meetings->reschedule($request->user(), $this->meeting($request, $meeting), $data['scheduled_at'], isset($data['duration_minutes']) ? (int) $data['duration_minutes'] : null);

        return response()->json(['data' => (new ZoomMeetingResource($row))->resolve()]);
    }

    public function cancel(Request $request, string $meeting): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:300']]);
        $row = $this->meetings->cancel($request->user(), $this->meeting($request, $meeting), $data['reason'] ?? null);

        return response()->json(['data' => (new ZoomMeetingResource($row))->resolve()]);
    }

    public function join(Request $request, string $meeting): JsonResponse
    {
        $url = $this->meetings->joinUrl($request->user(), $this->meeting($request, $meeting));

        return response()->json(['data' => ['url' => $url]])->header('Cache-Control', 'no-store, private');
    }

    public function start(Request $request, string $meeting): JsonResponse
    {
        $url = $this->meetings->startUrl($request->user(), $this->meeting($request, $meeting));

        return response()->json(['data' => ['url' => $url]])->header('Cache-Control', 'no-store, private');
    }

    /** The participant's own timeline of one meeting (no links, no tokens). */
    public function history(Request $request, string $meeting): JsonResponse
    {
        $row = $this->meeting($request, $meeting);
        $events = \App\Models\ZoomMeetingEvent::where('zoom_meeting_id', $row->id)->whereNotIn('type', ['join_requested', 'start_requested'])->orderBy('id')->get(['type', 'created_at']);

        return response()->json(['data' => $events->map(fn ($e) => ['type' => $e->type, 'at' => $e->created_at?->toIso8601String()])]);
    }

    private function respond(array $result, int $status): JsonResponse
    {
        return response()->json(['data' => [
            'meeting' => (new ZoomMeetingResource($result['meeting']->loadMissing(['provider', 'student'])))->resolve(),
            'message' => $result['message'] ? (new ConversationMessageResource($result['message']->load(['sender', 'meeting'])))->resolve() : null,
            'duplicate' => $result['duplicate'],
        ]], $status);
    }

    private function conversation(Request $request, int $id): Conversation
    {
        $conversation = Conversation::findOrFail($id);
        abort_unless($conversation->includes($request->user()->id), 403);

        return $conversation;
    }

    private function meeting(Request $request, string $publicId): ZoomMeeting
    {
        $meeting = ZoomMeeting::where('public_id', $publicId)->firstOrFail();
        abort_unless($meeting->includes($request->user()->id), 403);

        return $meeting;
    }
}
