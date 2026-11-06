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
 * Israel DST 2026: clocks go forward Fri 2026-03-27 02:00 -> 03:00 (02:xx does
 * not exist) and back Sun 2026-10-25 02:00 -> 01:00 (01:xx happens twice).
 * Mocked-provider contract tests; no real Google call is made.
 */
class CalendarDstB4Test extends TestCase
{
    use RefreshDatabase;

    private const EVENTS_URL = 'https://www.googleapis.com/calendar/v3/calendars/primary/events*';

    private const TZ = 'Asia/Jerusalem';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function user(bool $connected = false): User
    {
        $user = User::create(['name' => 'S', 'email' => 's'.uniqid().'@example.com', 'password' => 'password']);

        if ($connected) {
            $user->forceFill([
                'google_id' => 'g-'.$user->id,
                'google_refresh_token' => Crypt::encryptString('r'),
                'google_access_token' => Crypt::encryptString('a'),
                'google_token_expires_at' => now()->addHour(),
                'google_scopes' => GoogleService::CALENDAR_SCOPES,
            ])->save();
        }

        return $user->refresh();
    }

    private function event(User $user, string $title, string $startUtc, int $minutes = 20): CalendarEvent
    {
        return CalendarEvent::create([
            'user_id' => $user->id, 'title' => $title, 'is_all_day' => false,
            'starts_at' => CarbonImmutable::parse($startUtc),
            'ends_at' => CarbonImmutable::parse($startUtc)->addMinutes($minutes),
        ]);
    }

    public function test_utc_to_jerusalem_offsets_flip_on_the_two_transition_dates(): void
    {
        $before = CarbonImmutable::parse('2026-03-26T23:59:00Z')->setTimezone(self::TZ);
        $after = CarbonImmutable::parse('2026-03-27T00:00:00Z')->setTimezone(self::TZ);

        $this->assertSame('2026-03-27T01:59:00+02:00', $before->toIso8601String());
        // 02:00 does not exist: the wall clock jumps straight to 03:00.
        $this->assertSame('2026-03-27T03:00:00+03:00', $after->toIso8601String());

        $first = CarbonImmutable::parse('2026-10-24T22:30:00Z')->setTimezone(self::TZ);
        $second = CarbonImmutable::parse('2026-10-24T23:30:00Z')->setTimezone(self::TZ);

        // 01:30 happens twice; the offset tells the two apart.
        $this->assertSame('2026-10-25T01:30:00+03:00', $first->toIso8601String());
        $this->assertSame('2026-10-25T01:30:00+02:00', $second->toIso8601String());
    }

    public function test_a_wall_clock_in_the_spring_gap_resolves_to_a_real_instant_and_round_trips(): void
    {
        $instant = CarbonImmutable::parse('2026-03-27 02:30:00', self::TZ);

        // The non-existent 02:30 lands after the gap, never before it.
        $this->assertSame('2026-03-27T03:30:00+03:00', $instant->setTimezone(self::TZ)->toIso8601String());
        $this->assertSame('2026-03-27T00:30:00+00:00', $instant->utc()->toIso8601String());
        $this->assertTrue($instant->utc()->setTimezone(self::TZ)->equalTo($instant));
    }

    public function test_an_ambiguous_autumn_wall_clock_resolves_deterministically_and_utc_round_trips(): void
    {
        $instant = CarbonImmutable::parse('2026-10-25 01:30:00', self::TZ);

        // The repeated hour resolves to one of its two real instants, never a made-up one.
        $this->assertContains($instant->utc()->toIso8601String(), ['2026-10-24T22:30:00+00:00', '2026-10-24T23:30:00+00:00']);
        $this->assertTrue($instant->utc()->setTimezone(self::TZ)->equalTo($instant));
    }

    public function test_the_local_event_api_stores_utc_and_keeps_the_same_instant_on_dst_days(): void
    {
        $user = $this->user();

        $cases = [
            '2026-03-27T03:30:00+03:00' => '2026-03-27T00:30:00+00:00',
            '2026-10-25T01:30:00+02:00' => '2026-10-24T23:30:00+00:00',
            '2026-10-25T01:30:00+03:00' => '2026-10-24T22:30:00+00:00',
        ];

        foreach ($cases as $sent => $utc) {
            $this->actingAs($user)->postJson('/api/v1/calendar/events', [
                'title' => 'DST '.$sent,
                'starts_at' => $sent,
                'ends_at' => CarbonImmutable::parse($sent)->addHour()->toIso8601String(),
            ])->assertCreated();

            $stored = CalendarEvent::where('title', 'DST '.$sent)->firstOrFail();
            $this->assertSame($utc, $stored->starts_at->utc()->toIso8601String());
        }
    }

    public function test_a_pushed_event_keeps_the_correct_offset_either_side_of_the_autumn_repeat(): void
    {
        $user = $this->user(true);
        Http::fake([self::EVENTS_URL => Http::response(['id' => 'g'], 200)]);

        $pairs = [
            ['2026-10-24T22:30:00Z', '2026-10-25T01:30:00+03:00'],
            ['2026-10-24T23:30:00Z', '2026-10-25T01:30:00+02:00'],
        ];

        foreach ($pairs as [$utc, $expected]) {
            app(GoogleCalendarService::class)->pushEvent($user, $this->event($user, 'x', $utc, 30));

            // The offset (whichever form) must pin the exact instant, so the two
            // 01:30s stay one hour apart on Google's side.
            Http::assertSent(fn ($request) => CarbonImmutable::parse($request['start']['dateTime'] ?? 'invalid')->equalTo(CarbonImmutable::parse($expected))
                && ($request['start']['timeZone'] ?? null) === self::TZ);
        }
    }

    public function test_an_all_day_event_spanning_the_spring_change_pushes_inclusive_days_with_an_exclusive_end(): void
    {
        $user = $this->user(true);
        Http::fake([self::EVENTS_URL => Http::response(['id' => 'g'], 200)]);

        // Thu 26 -> Sun 29 March, stored as Jerusalem midnights.
        $event = CalendarEvent::create([
            'user_id' => $user->id, 'title' => 'Trip', 'is_all_day' => true,
            'starts_at' => CarbonImmutable::parse('2026-03-26 00:00:00', self::TZ)->utc(),
            'ends_at' => CarbonImmutable::parse('2026-03-29 00:00:00', self::TZ)->utc(),
        ]);
        app(GoogleCalendarService::class)->pushEvent($user, $event);

        Http::assertSent(fn ($request) => ($request['start']['date'] ?? null) === '2026-03-26'
            && ($request['end']['date'] ?? null) === '2026-03-30');
    }

    public function test_items_window_for_the_25_hour_autumn_day(): void
    {
        $user = $this->user();
        $this->event($user, 'prev-day-last-minute', '2026-10-24T20:39:00Z'); // 23:39 +03:00 on the 24th
        $this->event($user, 'first-hour', '2026-10-24T21:00:00Z'); // 00:00 +03:00 on the 25th
        $this->event($user, 'last-hour', '2026-10-25T21:30:00Z'); // 23:30 +02:00 on the 25th
        $this->event($user, 'next-day', '2026-10-25T22:00:00Z'); // 00:00 +02:00 on the 26th

        $titles = collect($this->actingAs($user)->getJson('/api/v1/calendar/items?start=2026-10-25&end=2026-10-25')
            ->assertOk()->json('data'))->pluck('title')->all();

        $this->assertEqualsCanonicalizing(['first-hour', 'last-hour'], $titles);
    }

    public function test_items_window_for_the_23_hour_spring_day(): void
    {
        $user = $this->user();
        $this->event($user, 'before', '2026-03-26T21:39:00Z'); // 23:39 +02:00 on the 26th
        $this->event($user, 'midnight', '2026-03-26T22:00:00Z'); // 00:00 +02:00 on the 27th
        $this->event($user, 'late', '2026-03-27T20:30:00Z'); // 23:30 +03:00 on the 27th
        $this->event($user, 'after', '2026-03-27T21:00:00Z'); // 00:00 +03:00 on the 28th

        $titles = collect($this->actingAs($user)->getJson('/api/v1/calendar/items?start=2026-03-27&end=2026-03-27')
            ->assertOk()->json('data'))->pluck('title')->all();

        $this->assertEqualsCanonicalizing(['midnight', 'late'], $titles);
    }

    public function test_google_events_on_dst_dates_import_as_the_right_utc_instants(): void
    {
        CarbonImmutable::setTestNow('2026-10-20T10:00:00Z');
        $user = $this->user(true);

        Http::fake([self::EVENTS_URL => Http::response(['items' => [
            ['id' => 'after-fall', 'summary' => 'After', 'start' => ['dateTime' => '2026-10-25T09:00:00', 'timeZone' => self::TZ], 'end' => ['dateTime' => '2026-10-25T10:00:00', 'timeZone' => self::TZ]],
            // Spans the repeated hour: 00:30 (+03:00) to 02:30 (+02:00) is 3 real hours.
            ['id' => 'across', 'summary' => 'Across', 'start' => ['dateTime' => '2026-10-25T00:30:00+03:00'], 'end' => ['dateTime' => '2026-10-25T02:30:00+02:00']],
            ['id' => 'allday', 'summary' => 'Day', 'start' => ['date' => '2026-10-25'], 'end' => ['date' => '2026-10-26']],
        ]], 200)]);

        app(GoogleCalendarService::class)->importBusyBlocks($user);

        $this->assertSame('2026-10-25T07:00:00+00:00', CalendarBusyBlock::where('google_event_id', 'after-fall')->first()->starts_at->utc()->toIso8601String());

        $across = CalendarBusyBlock::where('google_event_id', 'across')->first();
        $this->assertSame(3 * 3600, $across->ends_at->getTimestamp() - $across->starts_at->getTimestamp());

        $day = CalendarBusyBlock::where('google_event_id', 'allday')->first();
        $this->assertSame('2026-10-24T21:00:00+00:00', $day->starts_at->utc()->toIso8601String());
        // The 25-hour day: the exclusive end is 25 real hours after its start.
        $this->assertSame(25 * 3600, $day->ends_at->getTimestamp() - $day->starts_at->getTimestamp());
    }

    public function test_the_calendar_zone_ignores_the_server_default_timezone(): void
    {
        $previous = date_default_timezone_get();
        date_default_timezone_set('America/Los_Angeles');

        try {
            $this->assertSame('Asia/Jerusalem', GoogleCalendarService::timeZone());
            $this->assertSame('2026-03-27T03:00:00+03:00', CarbonImmutable::parse('2026-03-27T00:00:00Z')->setTimezone(GoogleCalendarService::timeZone())->toIso8601String());
        } finally {
            date_default_timezone_set($previous);
        }
    }
}
