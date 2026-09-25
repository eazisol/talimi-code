<?php

namespace Tests\Feature;

use App\Models\CalendarEvent;
use App\Models\CalendarBusyBlock;
use App\Models\User;
use App\Services\GoogleCalendarService;
use App\Services\GoogleService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Talimi's calendar runs on Israel time, whatever the server or device is set to. */
class CalendarTimeZoneTest extends TestCase
{
    use RefreshDatabase;

    private const EVENTS_URL = 'https://www.googleapis.com/calendar/v3/calendars/primary/events*';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
    }

    private function connectedUser(): User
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

    public function test_the_calendar_time_zone_is_jerusalem(): void
    {
        $this->assertSame('Asia/Jerusalem', GoogleCalendarService::timeZone());
    }

    public function test_a_pushed_event_names_jerusalem_as_its_zone(): void
    {
        $user = $this->connectedUser();
        Http::fake([self::EVENTS_URL => Http::response(['id' => 'g-1'], 200)]);

        // 14:00 Jerusalem in winter is 12:00 UTC.
        $event = CalendarEvent::create([
            'user_id' => $user->id,
            'title' => 'Revision block',
            'starts_at' => CarbonImmutable::parse('2027-01-15T12:00:00Z'),
            'ends_at' => CarbonImmutable::parse('2027-01-15T13:00:00Z'),
            'is_all_day' => false,
        ]);

        app(GoogleCalendarService::class)->pushEvent($user, $event);

        Http::assertSent(function ($request) {
            $start = $request['start'] ?? [];

            return ($start['timeZone'] ?? null) === 'Asia/Jerusalem'
                && ($request['end']['timeZone'] ?? null) === 'Asia/Jerusalem'
                // The instant itself still travels as an offset-bearing timestamp.
                && str_contains((string) ($start['dateTime'] ?? ''), '2027-01-15');
        });
    }

    public function test_an_offsetless_google_event_uses_its_jerusalem_zone(): void
    {
        $user = $this->connectedUser();
        $now = CarbonImmutable::parse('2027-01-10T12:00:00Z');

        Http::fake([self::EVENTS_URL => Http::response([
            'items' => [[
                'id' => 'jerusalem-1pm',
                'summary' => 'One o’clock event',
                'start' => ['dateTime' => '2027-01-15T13:00:00', 'timeZone' => 'Asia/Jerusalem'],
                'end' => ['dateTime' => '2027-01-15T14:00:00', 'timeZone' => 'Asia/Jerusalem'],
            ]],
        ], 200)]);

        app(GoogleCalendarService::class)->importBusyBlocks($user, $now);

        $block = CalendarBusyBlock::where('google_event_id', 'jerusalem-1pm')->firstOrFail();
        $this->assertSame('2027-01-15T13:00:00+02:00', $block->starts_at->setTimezone('Asia/Jerusalem')->toIso8601String());
    }
}
