<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\GoogleApiException;
use App\Http\Controllers\Controller;
use App\Models\CalendarBusyBlock;
use App\Models\CalendarEvent;
use App\Models\CalendarEventLink;
use App\Models\MentorSession;
use App\Services\GoogleCalendarService;
use App\Services\GoogleService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GoogleCalendarController extends Controller
{
    public function __construct(
        private readonly GoogleService $google,
        private readonly GoogleCalendarService $calendar,
    ) {}

    public function status(Request $request): JsonResponse
    {
        $user = $request->user();
        $connected = $this->google->hasCalendarAccess($user);

        return response()->json([
            'connected' => $connected,
            // The Google account, not the Talimi login (they can differ).
            'email' => $connected ? $user->google_email : null,
            'last_synced_at' => $user->google_calendar_synced_at?->toIso8601String(),
            'window' => [
                'months_behind' => GoogleCalendarService::MONTHS_BEHIND,
                'months_ahead' => GoogleCalendarService::MONTHS_AHEAD,
                'start' => $this->calendar->windowStart()->toIso8601String(),
                'end' => $this->calendar->windowEnd()->toIso8601String(),
            ],
            'synced_events' => $connected
                ? CalendarEventLink::where('user_id', $user->id)->count()
                : 0,
            'busy_blocks' => $connected
                ? CalendarBusyBlock::where('user_id', $user->id)->count()
                : 0,
        ]);
    }

    /** Return every calendar item belonging to the authenticated user. */
    public function items(Request $request): JsonResponse
    {
        $data = $request->validate([
            'start' => ['nullable', 'date'],
            'end' => ['nullable', 'date', 'after_or_equal:start'],
        ]);

        // Day boundaries are Jerusalem wall-clock days, not UTC ones: the app
        // renders an Israel-time grid, so a UTC midnight window would clip the
        // first hours of the week and spill into the next one.
        $tz = GoogleCalendarService::timeZone();
        $start = (isset($data['start'])
            ? CarbonImmutable::parse($data['start'], $tz)->startOfDay()
            : CarbonImmutable::now($tz)->subMonth()->startOfDay())->utc();
        $end = (isset($data['end'])
            ? CarbonImmutable::parse($data['end'], $tz)->endOfDay()
            : CarbonImmutable::now($tz)->addMonth()->endOfDay())->utc();
        $user = $request->user();

        $sessions = MentorSession::query()
            ->with(['mentor', 'student'])
            ->where(fn ($query) => $query
                ->where('mentor_id', $user->id)
                ->orWhere('student_id', $user->id))
            ->whereBetween('scheduled_at', [$start, $end])
            ->get()
            ->map(function ($session) use ($user) {
                $counterpart = $session->mentor_id === $user->id ? $session->student : $session->mentor;
                $startsAt = CarbonImmutable::parse($session->scheduled_at);

                return [
                    'id' => 'session-'.$session->id,
                    'source' => 'session',
                    'title' => $session->topic ?: 'Mentor session',
                    'starts_at' => $startsAt->utc()->toIso8601String(),
                    'ends_at' => $startsAt->addMinutes(max(5, (int) $session->duration_minutes))->utc()->toIso8601String(),
                    'is_all_day' => false,
                    'status' => $session->status,
                    'session_type' => $session->type,
                    'counterpart_name' => $counterpart?->name,
                ];
            });

        // Chat video meetings that are not part of a booking (a booking's meeting already appears as its session).
        $meetings = \App\Models\ZoomMeeting::query()
            ->where(fn ($query) => $query->where('provider_id', $user->id)->orWhere('student_id', $user->id))
            ->whereNull('mentor_session_id')->whereIn('status', ['scheduled', 'ready', 'in_progress', 'completed'])
            ->whereBetween('scheduled_at', [$start, $end])->with(['provider', 'student'])->get()
            ->map(function ($meeting) use ($user) {
                $startsAt = CarbonImmutable::parse($meeting->scheduled_at);
                $counterpart = $meeting->provider_id === $user->id ? $meeting->student : $meeting->provider;

                return [
                    'id' => 'zoom-'.$meeting->public_id,
                    'source' => 'session',
                    'title' => $meeting->topic ?: 'Zoom video meeting',
                    'starts_at' => $startsAt->utc()->toIso8601String(),
                    'ends_at' => $startsAt->addMinutes(max(5, (int) $meeting->duration_minutes))->utc()->toIso8601String(),
                    'is_all_day' => false,
                    'status' => $meeting->status === 'completed' ? 'completed' : 'upcoming',
                    'session_type' => 'zoom',
                    'counterpart_name' => $counterpart?->name,
                ];
            });

        $busyBlocks = CalendarBusyBlock::query()
            ->where('user_id', $user->id)
            ->where('starts_at', '<=', $end)
            ->where('ends_at', '>=', $start)
            ->get()
            ->map(fn ($block) => [
                'id' => 'google-'.$block->id,
                'source' => 'google',
                'title' => $block->summary ?: 'Busy',
                'starts_at' => $block->starts_at?->utc()->toIso8601String(),
                'ends_at' => $block->ends_at?->utc()->toIso8601String(),
                'is_all_day' => (bool) $block->is_all_day,
                'status' => 'busy',
                'session_type' => null,
                'counterpart_name' => null,
            ]);

        $events = CalendarEvent::query()
            ->where('user_id', $user->id)
            ->where('starts_at', '<=', $end)
            ->where('ends_at', '>=', $start)
            ->get()
            ->map(fn (CalendarEvent $event) => [
                'id' => 'event-'.$event->id,
                'event_id' => $event->id,
                'source' => 'event',
                'title' => $event->title,
                'starts_at' => $event->starts_at?->utc()->toIso8601String(),
                'ends_at' => $event->ends_at?->utc()->toIso8601String(),
                'is_all_day' => (bool) $event->is_all_day,
                'status' => 'planned',
                'session_type' => null,
                'counterpart_name' => null,
                'location' => $event->location,
                'description' => $event->description,
                'synced_to_google' => (bool) $event->google_event_id,
            ]);

        return response()->json([
            'data' => $sessions->concat($meetings)->concat($busyBlocks)->concat($events)->sortBy('starts_at')->values(),
        ]);
    }

    /**
     * Runs the sync inline so the UI can report what changed.
     *
     * The work is time-boxed: whatever does not fit is finished on the queue and
     * reported back as `queued`. Failures are classified rather than collapsed
     * into one status, and none of them is a 502 — that belongs to the gateway,
     * and returning it here made a Google problem look like an outage.
     */
    public function sync(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $this->google->hasCalendarAccess($user)) {
            return $this->googleError(GoogleApiException::notConnected());
        }

        try {
            $result = $this->calendar->syncUser(
                $user,
                budgetSeconds: (float) config('services.google.calendar_sync_budget', GoogleCalendarService::DEFAULT_BUDGET_SECONDS),
            );
        } catch (GoogleApiException $e) {
            return $this->googleError($e);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Calendar sync failed unexpectedly. Please try again.',
                'code' => 'GOOGLE_CALENDAR_FAILED',
            ], 500);
        }

        return response()->json([
            'message' => $result['queued']
                ? 'Calendar sync started — the rest is finishing in the background.'
                : 'Calendar synced',
            'result' => $result,
            'last_synced_at' => $user->fresh()->google_calendar_synced_at?->toIso8601String(),
        ]);
    }

    /** One place that turns a classified Google failure into a response. */
    private function googleError(GoogleApiException $e): JsonResponse
    {
        if ($e->shouldReport()) {
            report($e);
        }

        $response = response()->json([
            'message' => $e->getMessage(),
            'code' => $e->code('GOOGLE_CALENDAR'),
        ], $e->status());

        if ($e->retryAfter) {
            $response->header('Retry-After', (string) $e->retryAfter);
        }

        return $response;
    }

    /**
     * Disconnect Calendar only. Past events already written to Google are left
     * untouched; only the local links and cached busy times are cleared.
     */
    public function disconnect(Request $request): JsonResponse
    {
        $user = $request->user();

        CalendarEventLink::where('user_id', $user->id)->delete();
        CalendarBusyBlock::where('user_id', $user->id)->delete();

        $this->google->revoke($user, GoogleService::CALENDAR_SCOPES);
        $user->forceFill(['google_calendar_synced_at' => null])->save();

        return response()->json(['message' => 'Google Calendar disconnected']);
    }
}
