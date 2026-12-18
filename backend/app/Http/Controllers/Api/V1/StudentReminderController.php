<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CalendarEvent;
use App\Models\StudentAssignment;
use App\Models\StudentExam;
use App\Models\StudentGoal;
use App\Models\StudentMilestone;
use App\Models\StudentReminder;
use App\Services\GoogleCalendarService;
use App\Services\ReminderDelivery;
use App\Support\ListCap;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class StudentReminderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        app(ReminderDelivery::class)->deliverDueFor($request->user()->id);

        $query = StudentReminder::where('user_id', $request->user()->id)
            ->orderBy('remind_at');

        if ($request->boolean('pending_only')) {
            $query->whereNull('sent_at');
        }

        $rows = ListCap::apply($query, $request)->get();

        return response()->json(['data' => $rows->map(fn (StudentReminder $r) => $this->row($r))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $addToCalendar = $request->boolean('add_to_calendar');

        $reminder = StudentReminder::create([
            ...$data,
            'user_id' => $request->user()->id,
            'channel' => StudentReminder::CHANNEL_IN_APP,
        ]);

        if ($addToCalendar && isset($data['remind_at'])) {
            $this->linkCalendarEvent($request, $reminder, $data);
        }

        return response()->json(['reminder' => $this->row($reminder->fresh())], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return response()->json(['reminder' => $this->row($this->scoped($request, $id))]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $reminder = $this->scoped($request, $id);
        $data = $this->validated($request, partial: true);
        // Channel stays in-app for this phase; never open email/push here.
        unset($data['channel']);
        // Moving the time (snooze or edit) re-arms the reminder: a reminder that already fired
        // must fire again at its new time instead of staying "sent" forever.
        if (array_key_exists('remind_at', $data)) {
            $data['sent_at'] = null;
        }
        $reminder->update($data);

        // Sync the linked calendar event when time or title changes.
        if ($reminder->calendar_event_id && $event = CalendarEvent::find($reminder->calendar_event_id)) {
            $updateEvent = [];
            if (array_key_exists('title', $data)) {
                $updateEvent['title'] = $data['title'];
            }
            if (array_key_exists('description', $data)) {
                $updateEvent['description'] = $data['description'];
            }
            if (array_key_exists('remind_at', $data) && isset($data['remind_at'])) {
                $updateEvent['starts_at'] = $data['remind_at'];
                $updateEvent['ends_at'] = $data['remind_at']->addHour();
            }
            if ($updateEvent) {
                $event->update($updateEvent);
                $this->trySyncEventToGoogle($request, $event);
            }
        }

        // Allow adding to calendar on edit if not already linked.
        if ($request->boolean('add_to_calendar') && ! $reminder->calendar_event_id) {
            $fresh = $reminder->fresh();
            $remind_at = $fresh->remind_at;
            if ($remind_at) {
                $this->linkCalendarEvent($request, $fresh, ['remind_at' => $remind_at, 'title' => $fresh->title, 'description' => $fresh->description]);
            }
        }

        return response()->json(['reminder' => $this->row($reminder->fresh())]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $reminder = $this->scoped($request, $id);

        // Clean up the linked calendar event if one was created.
        if ($reminder->calendar_event_id) {
            $event = CalendarEvent::find($reminder->calendar_event_id);
            if ($event) {
                try {
                    app(GoogleCalendarService::class)->removePersonalEvent($request->user(), $event);
                } catch (\Throwable $e) {
                    Log::warning('Failed to remove calendar event on reminder delete', [
                        'reminder_id' => $reminder->id,
                        'calendar_event_id' => $reminder->calendar_event_id,
                        'error' => $e->getMessage(),
                    ]);
                }
                $event->delete();
            }
        }

        $reminder->delete();

        return response()->json(['message' => 'Reminder deleted']);
    }

    /** Create a CalendarEvent for this reminder and try to push it to Google. */
    private function linkCalendarEvent(Request $request, StudentReminder $reminder, array $data): void
    {
        try {
            $startsAt = $data['remind_at'];
            $endsAt = $startsAt instanceof CarbonImmutable ? $startsAt->addHour() : CarbonImmutable::parse($startsAt)->addHour();

            $event = CalendarEvent::create([
                'user_id' => $request->user()->id,
                'title' => $data['title'] ?? $reminder->title,
                'description' => $data['description'] ?? $reminder->description,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'is_all_day' => false,
            ]);

            $reminder->forceFill(['calendar_event_id' => $event->id])->save();

            $this->trySyncEventToGoogle($request, $event);
        } catch (\Throwable $e) {
            // A calendar-link failure must not prevent the reminder from being created.
            Log::warning('Failed to create calendar event for reminder', [
                'reminder_id' => $reminder->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** Push an event to Google Calendar — best-effort, never throws. */
    private function trySyncEventToGoogle(Request $request, CalendarEvent $event): void
    {
        try {
            app(GoogleCalendarService::class)->pushEvent($request->user(), $event);
        } catch (\Throwable $e) {
            Log::info('Google Calendar push skipped for reminder event', [
                'calendar_event_id' => $event->id,
                'reason' => $e->getMessage(),
            ]);
        }
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        $data = $request->validate([
            'title' => [$required, 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:2000'],
            'remind_at' => [$required, 'date'],
            'related_type' => ['nullable', Rule::in(['assignment', 'goal', 'exam', 'milestone'])],
            'related_id' => ['nullable', 'integer', 'required_with:related_type'],
        ]);

        // Store the instant, not the wall-clock text: "…T12:00:00+02:00" is 10:00 UTC.
        if (! empty($data['remind_at'])) {
            $data['remind_at'] = CarbonImmutable::parse($data['remind_at'])->utc();
        }

        if (! empty($data['related_type']) && ! empty($data['related_id'])) {
            $ownerId = $request->user()->id;
            $ok = match ($data['related_type']) {
                'assignment' => StudentAssignment::where('user_id', $ownerId)->whereKey($data['related_id'])->exists(),
                'goal' => StudentGoal::where('user_id', $ownerId)->whereKey($data['related_id'])->exists(),
                'exam' => StudentExam::where('user_id', $ownerId)->whereKey($data['related_id'])->exists(),
                'milestone' => StudentMilestone::where('user_id', $ownerId)->whereKey($data['related_id'])->exists(),
                default => false,
            };
            if (! $ok) {
                abort(404, 'Related item not found.');
            }
            $data['related_type'] = match ($data['related_type']) {
                'assignment' => StudentAssignment::class,
                'goal' => StudentGoal::class,
                'exam' => StudentExam::class,
                'milestone' => StudentMilestone::class,
            };
        } elseif ($partial && ! $request->hasAny(['related_type', 'related_id'])) {
            // A partial update that does not mention the relation (for example a rename) must keep it.
            unset($data['related_type'], $data['related_id']);
        } else {
            $data['related_type'] = null;
            $data['related_id'] = null;
        }

        return $data;
    }

    private function scoped(Request $request, int $id): StudentReminder
    {
        return StudentReminder::where('user_id', $request->user()->id)->findOrFail($id);
    }

    /** Reverse the morph class back to the short key the client knows. */
    private static function relatedKind(?string $morphClass): ?string
    {
        return match ($morphClass) {
            StudentAssignment::class => 'assignment',
            StudentGoal::class => 'goal',
            StudentExam::class => 'exam',
            StudentMilestone::class => 'milestone',
            default => null,
        };
    }

    /** @return array<string, mixed> */
    private function row(StudentReminder $reminder): array
    {
        return [
            'id' => $reminder->id,
            'title' => $reminder->title,
            'description' => $reminder->description,
            'remind_at' => $reminder->remind_at?->toIso8601String(),
            'channel' => $reminder->channel,
            'related_type' => self::relatedKind($reminder->related_type),
            'related_id' => $reminder->related_id,
            'sent_at' => $reminder->sent_at?->toIso8601String(),
            'calendar_event_id' => $reminder->calendar_event_id,
            'created_at' => $reminder->created_at?->toIso8601String(),
            'updated_at' => $reminder->updated_at?->toIso8601String(),
        ];
    }
}
