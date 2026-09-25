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
use Illuminate\Http\Request;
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

        return response()->json(['data' => MentorSessionResource::collection($query->get())]);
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

        // Unverified, unlisted or plan-inactive providers cannot take bookings.
        if (! $profile->isPubliclyVisible()) {
            throw new HttpResponseException(response()->json([
                'message' => 'This provider is not accepting bookings right now.',
                'code' => 'PROVIDER_UNAVAILABLE',
            ], 422));
        }

        $user = $request->user();
        if ($profile->user_id === $user->id) {
            throw ValidationException::withMessages(['mentor' => 'You cannot book yourself.']);
        }

        $tz = $profile->timezone ?: GoogleCalendarService::timeZone();
        $scheduled = CarbonImmutable::createFromFormat('Y-m-d H:i', "{$data['date']} {$data['time']}", $tz);

        if ($scheduled->isPast()) {
            throw ValidationException::withMessages(['time' => 'That slot is in the past.']);
        }

        if (! $this->slots->isBookable($profile, $scheduled)) {
            throw ValidationException::withMessages(['time' => 'That slot is no longer available.']);
        }

        $price = $data['type'] === 'chat' ? $profile->chat_price_cents : $profile->zoom_price_cents;

        $session = MentorSession::create([
            'mentor_profile_id' => $profile->id,
            'mentor_id' => $profile->user_id,
            'student_id' => $user->id,
            'type' => $data['type'],
            'status' => 'pending',
            'scheduled_at' => $scheduled->utc(),
            'duration_minutes' => $data['duration_minutes'] ?? 30,
            'timezone' => $tz,
            'topic' => $data['topic'] ?? null,
            'note' => $data['note'] ?? null,
            'price_cents' => $price,
        ]);

        // Make sure a conversation exists so both sides can chat about the booking.
        Conversation::firstOrCreate(
            ['student_id' => $user->id, 'mentor_id' => $profile->user_id],
            ['mentor_profile_id' => $profile->id, 'subject' => $data['topic'] ?? null]
        );

        $this->notifications->bookingRequested($session);
        SyncSessionToCalendarJob::dispatch($session);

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
            'meeting_url' => ['nullable', 'url', 'max:500'],
        ]);

        $session = $this->findForUser($request, $id);
        $user = $request->user();
        $isMentor = $session->mentor_id === $user->id;

        // Accepting, declining or completing is provider work; cancelling stays open to both sides.
        if ($isMentor && $data['action'] !== 'cancel') {
            $this->access->assertActive($user);
        }

        match ($data['action']) {
            'accept' => $this->guard($isMentor) && $session->update([
                'status' => 'upcoming',
                'meeting_url' => $data['meeting_url'] ?? $session->meeting_url ?? $this->fallbackMeetingUrl($session),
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

        $students = $sessions->groupBy('student_id')->map(function ($rows) {
            $student = $rows->first()->student;
            $completed = $rows->where('status', 'completed');

            return [
                'id' => $student?->id,
                'name' => $student?->name,
                'email' => $student?->email,
                'level' => $student?->level,
                'sessions_count' => $rows->count(),
                'completed_count' => $completed->count(),
                'total_spent' => round($completed->sum('price_cents') / 100, 2),
                'last_session_at' => $rows->max('scheduled_at')?->toIso8601String(),
                'next_session_at' => $rows->whereIn('status', ['pending', 'upcoming'])
                    ->where('scheduled_at', '>=', now())->min('scheduled_at')?->toIso8601String(),
            ];
        })->values();

        return response()->json(['data' => $students]);
    }

    private function guard(bool $allowed): bool
    {
        abort_unless($allowed, 403, 'Only the mentor can perform this action.');

        return true;
    }

    private function fallbackMeetingUrl(MentorSession $session): ?string
    {
        return $session->type === 'zoom'
            ? 'https://meet.google.com/lookup/talimi-'.$session->id
            : null;
    }

    private function findForUser(Request $request, int $id): MentorSession
    {
        $user = $request->user();
        $session = MentorSession::findOrFail($id);
        abort_unless($session->student_id === $user->id || $session->mentor_id === $user->id, 403);

        return $session;
    }
}
