<?php

namespace Tests\Feature;

use App\Models\CalendarBusyBlock;
use App\Models\CalendarEvent;
use App\Models\User;
use App\Services\GoogleService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Events the student adds on the calendar page: stored locally, mirrored onto
 * Google when it is connected, and never re-imported as a duplicate busy block.
 */
class CalendarEventTest extends TestCase
{
    use RefreshDatabase;

    private const EVENTS_URL = 'https://www.googleapis.com/calendar/v3/calendars/primary/events*';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
    }

    private function user(string $email = 'student@example.com', bool $googleConnected = false): User
    {
        $user = User::create(['name' => 'Student', 'email' => $email, 'password' => 'password']);

        if ($googleConnected) {
            $user->forceFill([
                'google_id' => 'g-'.$user->id,
                'google_refresh_token' => Crypt::encryptString('refresh-token'),
                'google_access_token' => Crypt::encryptString('access-token'),
                'google_token_expires_at' => now()->addHour(),
                'google_scopes' => GoogleService::CALENDAR_SCOPES,
            ])->save();
        }

        return $user->refresh();
    }

    private function payload(array $overrides = []): array
    {
        $start = CarbonImmutable::now()->addDays(2)->setTime(10, 0);

        return array_merge([
            'title' => 'Revision block',
            'starts_at' => $start->toIso8601String(),
            'ends_at' => $start->addHour()->toIso8601String(),
        ], $overrides);
    }

    public function test_a_student_can_add_an_event_without_google_connected(): void
    {
        $user = $this->user();

        $this->actingAs($user)
            ->postJson('/api/v1/calendar/events', $this->payload())
            ->assertCreated()
            ->assertJsonPath('event.title', 'Revision block')
            ->assertJsonPath('event.synced_to_google', false);

        $this->assertSame(1, CalendarEvent::where('user_id', $user->id)->count());
    }

    public function test_an_added_event_is_pushed_to_google_when_connected(): void
    {
        $user = $this->user(googleConnected: true);
        Http::fake([self::EVENTS_URL => Http::response(['id' => 'g-event-1'], 200)]);

        $this->actingAs($user)
            ->postJson('/api/v1/calendar/events', $this->payload())
            ->assertCreated()
            ->assertJsonPath('event.synced_to_google', true);

        $this->assertSame('g-event-1', CalendarEvent::first()->google_event_id);

        // The event Talimi wrote carries a marker Google hands back on import.
        Http::assertSent(fn ($request) => ($request['extendedProperties']['private']['talimi_event_id'] ?? null) !== null);
    }

    public function test_saving_still_succeeds_when_google_rejects_the_push(): void
    {
        $user = $this->user(googleConnected: true);
        Http::fake([self::EVENTS_URL => Http::response('nope', 503)]);

        $this->actingAs($user)
            ->postJson('/api/v1/calendar/events', $this->payload())
            ->assertCreated()
            ->assertJsonPath('event.synced_to_google', false)
            ->assertJsonStructure(['google_warning']);

        $this->assertSame(1, CalendarEvent::count());
    }

    public function test_events_appear_in_the_calendar_feed_and_can_be_removed(): void
    {
        $user = $this->user();
        $start = CarbonImmutable::now()->addDay()->setTime(9, 0);

        $id = $this->actingAs($user)
            ->postJson('/api/v1/calendar/events', $this->payload([
                'title' => 'Exam',
                'starts_at' => $start->toIso8601String(),
                'ends_at' => $start->addHours(2)->toIso8601String(),
                'location' => 'Hall B',
            ]))
            ->assertCreated()
            ->json('event.id');

        $items = $this->actingAs($user)
            ->getJson('/api/v1/calendar/items?start='.$start->subDays(2)->toDateString().'&end='.$start->addDays(2)->toDateString())
            ->assertOk()
            ->json('data');

        $event = collect($items)->firstWhere('source', 'event');
        $this->assertSame('Exam', $event['title']);
        $this->assertSame('Hall B', $event['location']);

        $this->actingAs($user)->deleteJson("/api/v1/calendar/events/{$id}")->assertOk();
        $this->assertSame(0, CalendarEvent::count());
    }

    public function test_one_student_cannot_touch_another_students_event(): void
    {
        $owner = $this->user();
        $other = $this->user('other@example.com');

        $id = $this->actingAs($owner)
            ->postJson('/api/v1/calendar/events', $this->payload())
            ->assertCreated()
            ->json('event.id');

        $this->actingAs($other)->putJson("/api/v1/calendar/events/{$id}", $this->payload(['title' => 'Hijacked']))->assertNotFound();
        $this->actingAs($other)->deleteJson("/api/v1/calendar/events/{$id}")->assertNotFound();

        $this->assertSame('Revision block', CalendarEvent::find($id)->title);
    }

    public function test_an_event_talimi_pushed_is_not_imported_back_as_a_busy_block(): void
    {
        $user = $this->user(googleConnected: true);
        $now = CarbonImmutable::now();

        Http::fake([self::EVENTS_URL => Http::response([
            'items' => [[
                'id' => 'g-event-1',
                'summary' => 'Revision block',
                'start' => ['dateTime' => $now->addDays(2)->toRfc3339String()],
                'end' => ['dateTime' => $now->addDays(2)->addHour()->toRfc3339String()],
                'extendedProperties' => ['private' => ['talimi_event_id' => '1']],
            ]],
        ], 200)]);

        app(\App\Services\GoogleCalendarService::class)->importBusyBlocks($user, $now);

        $this->assertSame(0, CalendarBusyBlock::count());
    }

    public function test_an_event_ending_before_it_starts_is_rejected(): void
    {
        $user = $this->user();
        $start = CarbonImmutable::now()->addDay();

        $this->actingAs($user)
            ->postJson('/api/v1/calendar/events', $this->payload([
                'starts_at' => $start->toIso8601String(),
                'ends_at' => $start->subHour()->toIso8601String(),
            ]))
            ->assertStatus(422);
    }
}
