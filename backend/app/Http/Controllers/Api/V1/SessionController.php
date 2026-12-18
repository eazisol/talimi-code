<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\MentorSessionResource;
use App\Jobs\SyncSessionToCalendarJob;
use App\Models\Conversation;
use App\Models\MentorProfile;
use App\Models\MentorSession;
use App\Services\GoogleCalendarService;
use App\Services\MentorSlotService;
use App\Services\NotificationService;
use App\Services\ProviderAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Database\UniqueConstraintViolationException;
use App\Support\ListCap;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SessionController extends Controller
{
    public function __construct(
        private readonly MentorSlotService $slots,
        private readonly NotificationService $notifications,
        private readonly ProviderAccess $access,
    ) {}

    /** Sessions for the authenticated user (student or mentor side). */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $status = $request->query('status');
        $scope = $request->query('scope', $user->role === 'mentor' ? 'mentor' : 'student');

        $query = MentorSession::query()
            ->with(['mentor', 'student', 'mentorProfile', 'review'])
            ->when($scope === 'mentor', fn ($q) => $q->where('mentor_id', $user->id))
            ->when($scope !== 'mentor', fn ($q) => $q->where('student_id', $user->id))
            ->when($status, fn ($q) => $q->where('status', $status))
            ->orderBy('scheduled_at');

        if ($request->boolean('upcoming')) {
            $query->whereIn('status', ['pending', 'upcoming'])
                ->where('scheduled_at', '>=', now());
        }

        return response()->json(['data' => MentorSessionResource::collection(ListCap::apply($query, $request)->get())]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $session = $this->findForUser($request, $id);

        return response()->json([
            'data' => new MentorSessionResource($session->load(['mentor', 'student', 'mentorProfile', 'review'])),
        ]);
    }

    /** Student books a slot on a mentor's calendar. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mentor' => ['required', 'string'],           // mentor profile slug
            'date' => ['required', 'date_format:Y-m-d'],
            'time' => ['required', 'date_format:H:i'],
            'type' => ['required', 'in:zoom,chat'],
            'duration_minutes' => ['nullable', 'integer', 'min:15', 'max:180'],
            'topic' => ['nullable', 'string', 'max:160'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        $profile = MentorProfile::query()
            ->with('user')
            ->where('slug', $data['mentor'])
            ->firstOrFail();

        $session = app(\App\Services\SessionBooking::class)->book(
            $request->user(),
            $profile,
            $data['date'],
            $data['time'],
            $data['type'],
            isset($data['duration_minutes']) ? (int) $data['duration_minutes'] : null,
            $data['topic'] ?? null,
            $data['note'] ?? null,
        );

        return response()->json([
            'data' => new MentorSessionResource($session->load(['mentor', 'student', 'mentorProfile'])),
        ], 201);
    }

    /** Mentor accepts / declines / completes; either party cancels. */
    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', 'in:accept,decline,cancel,complete'],
            'reason' => ['nullable', 'string', 'max:500'],
            'meeting_url' => ['nullable', 'string', 'max:500', 'url', 'regex:/^https:\/\/\S+$/i'],
        ]);

        $session = $this->findForUser($request, $id);
        $user = $request->user();
        $isMentor = $session->mentor_id === $user->id;

        // Accepting, declining or completing is provider work; cancelling stays open to both sides.
        if ($isMentor && $data['action'] !== 'cancel') {
            $this->access->assertActive($user);
        }

        // Authorization first: a student asking for provider-only work is refused with 403 whatever
        // state the session is in, so the response never depends on (or hints at) that state.
        if ($data['action'] !== 'cancel') {
            $this->guard($isMentor);
        }

        $this->assertTransition($session, $data['action']);

        // A session can only be completed once its start time has come. Otherwise a future
        // booking could be closed (and reviewed, and counted as earnings) before it happens.
        if ($data['action'] === 'complete' && $session->scheduled_at && $session->scheduled_at->isFuture()) {
            throw ValidationException::withMessages([
                'action' => 'This session has not started yet. You can mark it complete once it begins.',
            ]);
        }

        match ($data['action']) {
            'accept' => $this->guard($isMentor) && $session->update([
                'status' => 'upcoming',
                // No link is made up: without a real https link the session stays accepted with a pending link.
                'meeting_url' => $data['meeting_url'] ?? $session->meeting_url,
            ]),
            'decline' => $this->guard($isMentor) && $session->update([
                'status' => 'declined',
                'cancel_reason' => $data['reason'] ?? null,
                'cancelled_at' => now(),
            ]),
            'complete' => $this->guard($isMentor) && $session->update([
                'status' => 'completed',
                'completed_at' => now(),
            ]),
            default => $session->update([
                'status' => 'cancelled',
                'cancel_reason' => $data['reason'] ?? null,
                'cancelled_at' => now(),
            ]),
        };

        $fresh = $session->fresh()->load(['mentor', 'student', 'mentorProfile']);
        $this->notifications->sessionUpdated($fresh, $data['action'], $user);
        SyncSessionToCalendarJob::dispatch($fresh);

        return response()->json([
            'data' => new MentorSessionResource($fresh),
        ]);
    }

    /** Mentor's student roster derived from their sessions. */
    public function students(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->access->assertActive($user);

        $sessions = MentorSession::query()
            ->with('student')
            ->where('mentor_id', $user->id)
            ->orderByDesc('scheduled_at')
            ->get();

        $commission = \App\Services\CommissionCalculator::fromConfig();
        $now = now();

        $students = $sessions->groupBy('student_id')->map(function ($rows) use ($user, $commission, $now) {
            $student = $rows->first()->student;
            $completed = $rows->where('status', 'completed');
            // "Last" = the latest session that already took place; "Next" = the next CONFIRMED one (never a future cancelled/pending row).
            $tookPlace = $rows->filter(fn ($s) => $s->scheduled_at && $s->scheduled_at <= $now && in_array($s->status, ['completed', 'upcoming'], true));

            return [
                'id' => $student?->id,
                'name' => $student?->name,
                'email' => $student?->emailVisibleTo($user) ? $student->email : null,
                'level' => $student?->level,
                // D-5: an "active" student has at least one CONFIRMED (upcoming or completed) session; pending, declined and cancelled never count.
                'confirmed_count' => $rows->whereIn('status', ['upcoming', 'completed'])->count(),
                'sessions_count' => $rows->count(),
                'completed_count' => $completed->count(),
                // Net earnings after the platform fee, the same figure the Earnings page shows (feedback X-3).
                'earned_net' => round($completed->sum(fn ($s) => $commission->netCents((int) $s->price_cents)) / 100, 2),
                'total_spent' => round($completed->sum('price_cents') / 100, 2),
                'last_session_at' => $tookPlace->max('scheduled_at')?->toIso8601String(),
                'next_session_at' => $rows->where('status', 'upcoming')
                    ->where('scheduled_at', '>=', $now)->min('scheduled_at')?->toIso8601String(),
            ];
        })->values();

        return response()->json(['data' => $students]);
    }

    /** Allowed moves: pending -> upcoming | declined | cancelled; upcoming -> completed | cancelled. */
    private function assertTransition(MentorSession $session, string $action): void
    {
        $allowed = match ($action) {
            'accept', 'decline' => ['pending'],
            'complete' => ['upcoming'],
            default => ['pending', 'upcoming'],
        };

        if (! in_array($session->status, $allowed, true)) {
            throw new HttpResponseException(response()->json([
                'message' => "A {$session->status} session cannot be changed with '{$action}'.",
                'code' => 'INVALID_SESSION_TRANSITION',
            ], 422));
        }
    }

    /**
     * The provider manually sends a meeting link (Zoom, Google Meet or any https link) to the session's
     * student through the internal chat. Nothing is posted automatically and no meeting is created.
     *
     * Only the session's provider may call this, only for an accepted (upcoming) session, and the message
     * goes to the conversation between that provider and that student. If `meeting_url` is sent it becomes
     * the session's link; otherwise the link already on the session is used. A session without a real
     * link cannot be shared.
     */
    public function shareLink(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'meeting_url' => ['nullable', 'string', 'max:500', 'url', 'regex:/^https:\/\/\S+$/i'],
        ]);

        $session = $this->findForUser($request, $id);
        $user = $request->user();
        $this->guard($session->mentor_id === $user->id);
        $this->access->assertActive($user);

        if ($session->status !== 'upcoming') {
            throw ValidationException::withMessages(['session' => 'A meeting link can be shared for an accepted upcoming session only.']);
        }

        $url = $data['meeting_url'] ?? $session->meeting_url;
        if (! $url) {
            throw ValidationException::withMessages(['meeting_url' => 'Add a meeting link first.']);
        }

        if ($url !== $session->meeting_url) {
            $session->update(['meeting_url' => $url]);
            SyncSessionToCalendarJob::dispatch($session->fresh());
        }

        $conversation = Conversation::firstOrCreate(
            ['student_id' => $session->student_id, 'mentor_id' => $session->mentor_id],
            ['mentor_profile_id' => $session->mentor_profile_id]
        );

        $when = $session->scheduled_at->copy()->setTimezone($session->timezone ?: 'UTC')->format('Y-m-d H:i');
        $intro = match ($user->locale) {
            'ar' => 'رابط الاجتماع لجلستنا بتاريخ '.$when.': ',
            'he' => 'קישור לפגישה שלנו בתאריך '.$when.': ',
            default => 'Meeting link for our session on '.$when.': ',
        };
        $message = $conversation->messages()->create(['sender_id' => $user->id, 'body' => $intro.$url]);
        $conversation->update(['last_message_at' => now()]);
        $this->notifications->messageReceived($message);
        try {
            broadcast(new \App\Events\ConversationMessageSent($message));
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json([
            'data' => [
                'conversation_id' => $conversation->id,
                'message' => new \App\Http\Resources\ConversationMessageResource($message->load('sender')),
                'session' => new MentorSessionResource($session->fresh()->load(['mentor', 'student', 'mentorProfile'])),
            ],
        ], 201);
    }

    private function guard(bool $allowed): bool
    {
        abort_unless($allowed, 403, 'Only the mentor can perform this action.');

        return true;
    }

    private function findForUser(Request $request, int $id): MentorSession
    {
        $user = $request->user();
        $session = MentorSession::findOrFail($id);
        abort_unless($session->student_id === $user->id || $session->mentor_id === $user->id, 403);

        return $session;
    }
}
