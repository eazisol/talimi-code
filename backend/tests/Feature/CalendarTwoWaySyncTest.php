<?php

namespace Tests\Feature;

use App\Models\CalendarBusyBlock;
use App\Models\CalendarEvent;
use App\Models\User;
use App\Services\GoogleCalendarService;
use App\Services\GoogleService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Two-way sync: Talimi pushes what changed here, and adopts what changed in
 * Google. Neither side may quietly overwrite the other.
 */
class CalendarTwoWaySyncTest extends TestCase
{
    use RefreshDatabase;

    private const EVENTS_URL = 'https://www.googleapis.com/calendar/v3/calendars/primary/events*';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
    }

    private function user(): User
    {
        $user = User::create(['name' => 'Student', 'email' => 'student@example.com', 'password' => 'password']);

        $user->forceFill([
            'google_id' => 'g-1',
            'google_refresh_token' => Crypt::encryptString('refresh-token'),
            'google_access_token' => Crypt::encryptString('access-token'),
            'google_token_expires_at' => now()->addHour(),
            'google_scopes' => GoogleService::CALENDAR_SCOPES,
        ])->save();

        return $user->refresh();
    }

    private function calendar(): GoogleCalendarService
    {
        return app(GoogleCalendarService::class);
    }

    private function localEvent(User $user, CarbonImmutable $start, array $overrides = []): CalendarEvent
    {
        return CalendarEvent::create(array_merge([
            'user_id' => $user->id,
            'title' => 'Revision block',
            'starts_at' => $start,
            'ends_at' => $start->addHour(),
            'is_all_day' => false,
            'google_event_id' => 'g-event-1',
            'google_synced_at' => now()->subHour(),
        ], $overrides));
    }

    private function googleCopy(CalendarEvent $event, array $overrides = []): array
    {
        return array_merge([
            'id' => $event->google_event_id,
            'summary' => $event->title,
            'start' => ['dateTime' => CarbonImmutable::parse($event->starts_at)->toRfc3339String()],
            'end' => ['dateTime' => CarbonImmutable::parse($event->ends_at)->toRfc3339String()],
            'extendedProperties' => ['private' => ['talimi_event_id' => (string) $event->id]],
        ], $overrides);
    }

    public function test_an_edit_made_in_google_is_pulled_back_into_talimi(): void
    {
        $now = CarbonImmutable::now();
        $user = $this->user();
        $event = $this->localEvent($user, $now->addDays(2)->setTime(10, 0));

        $movedTo = $now->addDays(2)->setTime(14, 0);

        Http::fake([self::EVENTS_URL => Http::response([
            'items' => [$this->googleCopy($event, [
                'summary' => 'Renamed in Google',
                'location' => 'Library',
                'start' => ['dateTime' => $movedTo->toRfc3339String()],
                'end' => ['dateTime' => $movedTo->addHour()->toRfc3339String()],
            ])],
        ], 200)]);

        $this->calendar()->importBusyBlocks($user, $now);

        $event->refresh();
        $this->assertSame('Renamed in Google', $event->title);
        $this->assertSame('Library', $event->location);
        $this->assertSame($movedTo->startOfSecond()->toIso8601String(), CarbonImmutable::parse($event->starts_at)->startOfSecond()->toIso8601String());

        // It must not come back as a busy block on top of itself.
        $this->assertSame(0, CalendarBusyBlock::count());
    }

    public function test_an_event_deleted_in_google_is_removed_from_talimi(): void
    {
        $now = CarbonImmutable::now();
        $user = $this->user();
        $this->localEvent($user, $now->addDays(2)->setTime(10, 0));

        Http::fake([self::EVENTS_URL => Http::response(['items' => []], 200)]);

        $this->calendar()->importBusyBlocks($user, $now);

        $this->assertSame(0, CalendarEvent::count());
    }

    public function test_a_truncated_listing_never_deletes_anything(): void
    {
        $now = CarbonImmutable::now();
        $user = $this->user();
        $this->localEvent($user, $now->addDays(2)->setTime(10, 0));
        CalendarBusyBlock::create([
            'user_id' => $user->id,
            'google_event_id' => 'busy-1',
            'starts_at' => $now->addDays(3),
            'ends_at' => $now->addDays(3)->addHour(),
        ]);

        // Google says there is another page, and the budget is already spent.
        Http::fake([self::EVENTS_URL => Http::response(['items' => [], 'nextPageToken' => 'more'], 200)]);

        $this->calendar()->importBusyBlocks($user, $now, microtime(true) - 1);

        $this->assertSame(1, CalendarEvent::count());
        $this->assertSame(1, CalendarBusyBlock::count());
    }

    public function test_an_unchanged_event_is_not_pushed_again(): void
    {
        $now = CarbonImmutable::now();
        $user = $this->user();
        // Synced after its last local edit: Google already has this version.
        $this->localEvent($user, $now->addDays(2)->setTime(10, 0))
            ->forceFill(['google_synced_at' => now()->addMinute()])->save();

        Http::fake([self::EVENTS_URL => Http::response(['id' => 'unexpected'], 200)]);

        $this->assertSame(0, $this->calendar()->pushEvents($user, $now));
        Http::assertNothingSent();
    }

    public function test_a_local_edit_that_never_reached_google_is_retried(): void
    {
        $now = CarbonImmutable::now();
        $user = $this->user();
        $event = $this->localEvent($user, $now->addDays(2)->setTime(10, 0), [
            'google_event_id' => null,
            'google_synced_at' => null,
        ]);

        Http::fake([self::EVENTS_URL => Http::response(['id' => 'g-created-1'], 200)]);

        $this->assertSame(1, $this->calendar()->pushEvents($user, $now));
        $this->assertSame('g-created-1', $event->refresh()->google_event_id);
    }

    public function test_an_all_day_event_survives_a_round_trip_without_drifting(): void
    {
        $now = CarbonImmutable::now();
        $user = $this->user();
        $day = $now->addDays(3)->toDateString();

        // Stored the way the dialog sends it: Jerusalem midnight to 23:59:59, as UTC instants.
        $tz = GoogleCalendarService::timeZone();
        $event = $this->localEvent($user, CarbonImmutable::parse($day.' 00:00:00', $tz)->utc(), [
            'ends_at' => CarbonImmutable::parse($day.' 23:59:59', $tz)->utc(),
            'is_all_day' => true,
        ]);

        // Google echoes it back with its exclusive end date.
        Http::fake([self::EVENTS_URL => Http::response([
            'items' => [$this->googleCopy($event, [
                'start' => ['date' => $day],
                'end' => ['date' => CarbonImmutable::parse($day)->addDay()->toDateString()],
            ])],
        ], 200)]);

        $before = $event->updated_at;
        $this->calendar()->importBusyBlocks($user, $now);
        $event->refresh();

        // Same Jerusalem day, same length — and no pointless write.
        $this->assertSame($day, CarbonImmutable::parse($event->starts_at)->setTimezone($tz)->toDateString());
        $this->assertSame($day, CarbonImmutable::parse($event->ends_at)->setTimezone($tz)->toDateString());
        $this->assertTrue($event->is_all_day);
        $this->assertEquals($before, $event->updated_at);
    }
}
