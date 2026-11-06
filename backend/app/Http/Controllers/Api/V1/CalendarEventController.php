<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\GoogleApiException;
use App\Http\Controllers\Controller;
use App\Models\CalendarEvent;
use App\Services\GoogleCalendarService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * The student's own calendar entries. Bookings come from MentorSession and busy
 * times are imported from Google; these are the ones they add here themselves.
 */
class CalendarEventController extends Controller
{
    public function __construct(private readonly GoogleCalendarService $calendar) {}

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);

        $event = $request->user()->calendarEvents()->create($data);

        $warning = $this->mirrorToGoogle($request, $event);

        return response()->json(array_filter([
            'message' => 'Event added',
            'event' => $this->row($event->fresh()),
            'google_warning' => $warning,
        ]), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $event = $request->user()->calendarEvents()->findOrFail($id);
        $event->update($this->validated($request));

        $warning = $this->mirrorToGoogle($request, $event);

        return response()->json(array_filter([
            'message' => 'Event updated',
            'event' => $this->row($event->fresh()),
            'google_warning' => $warning,
        ]));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $event = $request->user()->calendarEvents()->findOrFail($id);

        $warning = null;

        try {
            $this->calendar->removePersonalEvent($request->user(), $event);
        } catch (GoogleApiException $e) {
            // The row still goes; a stale copy on Google is better than a delete
            // the student cannot complete.
            $warning = $e->getMessage();
            Log::warning('Could not remove event from Google', [
                'calendar_event_id' => $event->id,
                'error' => $e->getMessage(),
            ]);
        }

        $event->delete();

        return response()->json(array_filter([
            'message' => 'Event removed',
            'google_warning' => $warning,
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'location' => ['nullable', 'string', 'max:255'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after_or_equal:starts_at'],
            'is_all_day' => ['nullable', 'boolean'],
        ]);

        $data['is_all_day'] = (bool) ($data['is_all_day'] ?? false);
        // Store the instant as UTC. Assigning a Carbon that carries a +03:00 offset
        // would otherwise save its wall-clock digits as if they were UTC.
        $data['starts_at'] = CarbonImmutable::parse($data['starts_at'])->utc();
        $data['ends_at'] = CarbonImmutable::parse($data['ends_at'])->utc();

        return $data;
    }

    /**
     * Saving the event must not fail because Google is unreachable, so a push
     * problem comes back as a warning beside a successful write.
     */
    private function mirrorToGoogle(Request $request, CalendarEvent $event): ?string
    {
        try {
            $this->calendar->pushEvent($request->user(), $event);

            return null;
        } catch (GoogleApiException $e) {
            Log::warning('Could not push event to Google', [
                'calendar_event_id' => $event->id,
                'error' => $e->getMessage(),
            ]);

            return $e->getMessage();
        }
    }

    /** @return array<string, mixed> */
    private function row(CalendarEvent $event): array
    {
        return [
            'id' => $event->id,
            'title' => $event->title,
            'description' => $event->description,
            'location' => $event->location,
            'starts_at' => $event->starts_at?->toIso8601String(),
            'ends_at' => $event->ends_at?->toIso8601String(),
            'is_all_day' => (bool) $event->is_all_day,
            'synced_to_google' => (bool) $event->google_event_id,
        ];
    }
}
