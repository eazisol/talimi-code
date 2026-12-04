<?php

namespace Tests\Feature;

use App\Integrations\Security\EndpointGuard;
use App\Jobs\SyncSessionToCalendarJob;
use App\Models\Conversation;
use App\Models\MentorProfile;
use App\Models\MentorSession;
use App\Models\User;
use App\Models\ZoomMeeting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Slices B and C: chat video meetings through a MOCKED Zoom REST API. Not a live Zoom proof. */
class ZoomMeetingChatTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;
    private int $zoomId = 5550000;

    protected function setUp(): void
    {
        parent::setUp();
        EndpointGuard::$resolver = fn (string $host) => ['93.184.216.34'];
        Cache::flush();
        $this->configureZoom();
    }

    protected function tearDown(): void
    {
        EndpointGuard::$resolver = null;
        parent::tearDown();
    }

    private function configureZoom(string $hosts = 'host1@example.com', bool $enabled = true): void
    {
        config(['services.zoom.enabled' => $enabled, 'services.zoom.account_id' => 'acct_000000', 'services.zoom.client_id' => 'client_000000',
            'services.zoom.client_secret' => 'secret-000000', 'services.zoom.host_emails' => $hosts, 'services.zoom.max_duration_minutes' => 60]);
    }

    private function fakeZoom(int $createStatus = 201): void
    {
        Http::swap(new Factory());
        Http::fake([
            'zoom.us/oauth/token*' => Http::response(['access_token' => 'zoom-token-secret', 'expires_in' => 3600, 'scope' => 'meeting:write:meeting:admin'], 200),
            'api.zoom.us/v2/users/*/meetings' => fn () => Http::response($createStatus === 201 ? [
                'id' => ++$this->zoomId, 'uuid' => 'uuid'.$this->zoomId, 'host_id' => 'h1', 'join_url' => 'https://zoom.us/j/'.$this->zoomId.'?pwd=JOINPWD',
                'start_url' => 'https://zoom.us/s/'.$this->zoomId.'?zak=SECRETHOSTKEY',
            ] : ['code' => 1001, 'message' => 'boom'], $createStatus),
            'api.zoom.us/v2/meetings/*' => fn ($r) => $r->method() === 'GET'
                ? Http::response(['id' => 1, 'start_url' => 'https://zoom.us/s/1?zak=SECRETHOSTKEY', 'join_url' => 'https://zoom.us/j/1'], 200)
                : Http::response('', 204),
        ]);
    }

    private function user(string $role, bool $plan = false): User
    {
        $this->n++;
        $u = User::create(['name' => ucfirst($role).$this->n, 'email' => "{$role}{$this->n}@example.com", 'password' => 'password', 'role' => $role]);
        $u->forceFill(['provider_plan_active' => $plan, 'provider_plan_activated_at' => $plan ? now() : null, 'locale' => 'en'])->save();

        return $u->fresh();
    }

    /** @return array{0: User, 1: User, 2: Conversation, 3: MentorProfile} */
    private function chat(): array
    {
        $provider = $this->user('mentor', true);
        $profile = MentorProfile::create(['user_id' => $provider->id, 'slug' => 'm-'.$provider->id, 'profession' => 'Tutor', 'verification_status' => 'approved', 'is_listed' => true, 'timezone' => 'UTC']);
        $student = $this->user('student');
        $conversation = Conversation::create(['student_id' => $student->id, 'mentor_id' => $provider->id, 'mentor_profile_id' => $profile->id]);

        return [$provider, $student, $conversation, $profile];
    }

    private function zoomPosts(): int
    {
        return Http::recorded(fn ($r) => $r->method() === 'POST' && str_contains($r->url(), '/meetings'))->count();
    }

    public function test_without_zoom_configuration_the_video_button_is_honestly_unavailable_and_nothing_is_created(): void
    {
        $this->configureZoom('', false);
        [$provider, $student, $c] = $this->chat();
        $this->actingAs($provider)->getJson("/api/v1/conversations/{$c->id}/meetings/options")->assertOk()->assertJsonPath('data.available', false);
        $this->actingAs($provider)->postJson("/api/v1/conversations/{$c->id}/meetings", ['mode' => 'instant'])->assertStatus(503)->assertJsonPath('code', 'ZOOM_NOT_CONFIGURED');
        $this->assertSame(0, ZoomMeeting::count());
        $this->assertSame(0, $c->messages()->count());
    }

    public function test_provider_creates_an_instant_meeting_the_student_gets_a_card_and_no_link_leaks(): void
    {
        $this->fakeZoom();
        [$provider, $student, $c] = $this->chat();
        $res = $this->actingAs($provider)->postJson("/api/v1/conversations/{$c->id}/meetings", ['mode' => 'instant', 'topic' => 'Calculus help'])->assertCreated();
        $json = $res->getContent();
        foreach (['SECRETHOSTKEY', 'JOINPWD', 'zoom-token-secret', 'zak='] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
        $this->assertSame('ready', $res->json('data.meeting.status'));
        $this->assertNotNull($res->json('data.message.meeting'));

        $thread = $this->actingAs($student)->getJson("/api/v1/conversations/{$c->id}")->assertOk();
        $this->assertSame('Calculus help', $thread->json('data.messages.0.meeting.topic'));
        foreach (['SECRETHOSTKEY', 'JOINPWD'] as $secret) {
            $this->assertStringNotContainsString($secret, $thread->getContent());
        }
        $this->assertDatabaseHas('notifications', ['user_id' => $student->id, 'type' => 'meeting.created']);
        // the host start URL is never persisted anywhere
        $this->assertStringNotContainsString('SECRETHOSTKEY', json_encode(\DB::table('zoom_meetings')->get()).json_encode(\DB::table('zoom_meeting_events')->get()).json_encode(\DB::table('conversation_messages')->get()));
        // the join link is stored encrypted
        $this->assertStringNotContainsString('JOINPWD', (string) \DB::table('zoom_meetings')->value('join_url'));
    }

    public function test_repeated_clicks_and_retries_never_create_a_second_meeting(): void
    {
        $this->fakeZoom();
        [$provider, , $c] = $this->chat();
        $a = $this->actingAs($provider)->postJson("/api/v1/conversations/{$c->id}/meetings", ['mode' => 'instant', 'idempotency_key' => 'k-1'])->assertCreated();
        $b = $this->actingAs($provider)->postJson("/api/v1/conversations/{$c->id}/meetings", ['mode' => 'instant', 'idempotency_key' => 'k-1'])->assertOk();
        $c2 = $this->actingAs($provider)->postJson("/api/v1/conversations/{$c->id}/meetings", ['mode' => 'instant', 'idempotency_key' => 'k-2'])->assertOk();
        $this->assertSame($a->json('data.meeting.id'), $b->json('data.meeting.id'));
        $this->assertSame($a->json('data.meeting.id'), $c2->json('data.meeting.id'));
        $this->assertTrue($b->json('data.duplicate'));
        $this->assertSame(1, $this->zoomPosts());
        $this->assertSame(1, ZoomMeeting::count());
        $this->assertSame(1, $c->messages()->count());
    }

    public function test_zoom_failure_is_reported_nothing_is_posted_and_a_retry_can_succeed(): void
    {
        $this->fakeZoom(500);
        [$provider, $student, $c] = $this->chat();
        $this->actingAs($provider)->postJson("/api/v1/conversations/{$c->id}/meetings", ['mode' => 'instant', 'idempotency_key' => 'k-9'])->assertStatus(502)->assertJsonPath('code', 'ZOOM_UNAVAILABLE');
        $this->assertSame('failed', ZoomMeeting::first()->status);
        $this->assertSame(0, $c->messages()->count());
        $this->assertDatabaseMissing('notifications', ['user_id' => $student->id, 'type' => 'meeting.created']);
        $this->fakeZoom();
        $this->actingAs($provider)->postJson("/api/v1/conversations/{$c->id}/meetings", ['mode' => 'instant', 'idempotency_key' => 'k-9'])->assertCreated();
    }

    public function test_only_chat_participants_can_see_or_act_and_a_student_can_only_request(): void
    {
        $this->fakeZoom();
        [$provider, $student, $c] = $this->chat();
        $outsider = $this->user('student');
        $this->actingAs($outsider)->getJson("/api/v1/conversations/{$c->id}/meetings/options")->assertForbidden();
        $this->actingAs($outsider)->postJson("/api/v1/conversations/{$c->id}/meetings", ['mode' => 'instant'])->assertForbidden();

        $m = $this->actingAs($provider)->postJson("/api/v1/conversations/{$c->id}/meetings", ['mode' => 'instant'])->assertCreated()->json('data.meeting.id');
        $this->actingAs($outsider)->postJson("/api/v1/zoom-meetings/{$m}/join")->assertForbidden();
        $this->actingAs($outsider)->postJson("/api/v1/zoom-meetings/{$m}/cancel")->assertForbidden();
        $this->actingAs($student)->postJson("/api/v1/zoom-meetings/{$m}/start")->assertForbidden();
        $this->actingAs($student)->postJson("/api/v1/zoom-meetings/{$m}/reschedule", ['scheduled_at' => now()->addDay()->toIso8601String()])->assertForbidden();

        $req = $this->actingAs($student)->postJson("/api/v1/conversations/{$c->id}/meetings", ['topic' => 'Please', 'scheduled_at' => now()->addDays(2)->toIso8601String()])->assertCreated();
        $this->assertSame('requested', $req->json('data.meeting.status'));
        $this->assertSame(1, $this->zoomPosts(), 'a student request never creates a Zoom meeting');
        $this->actingAs($student)->postJson("/api/v1/conversations/{$c->id}/meetings", ['topic' => 'Again'])->assertStatus(422);
    }

    public function test_join_and_start_links_come_only_from_authorized_no_store_endpoints(): void
    {
        $this->fakeZoom();
        [$provider, $student, $c] = $this->chat();
        $m = $this->actingAs($provider)->postJson("/api/v1/conversations/{$c->id}/meetings", ['mode' => 'instant'])->assertCreated()->json('data.meeting.id');

        $join = $this->actingAs($student)->postJson("/api/v1/zoom-meetings/{$m}/join")->assertOk();
        $this->assertStringContainsString('JOINPWD', $join->json('data.url'));
        $this->assertStringContainsString('no-store', $join->headers->get('Cache-Control'));
        $start = $this->actingAs($provider)->postJson("/api/v1/zoom-meetings/{$m}/start")->assertOk();
        $this->assertStringContainsString('zak=', $start->json('data.url'));
        $this->assertStringContainsString('no-store', $start->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('SECRETHOSTKEY', json_encode(\DB::table('zoom_meeting_events')->get()));
    }

    public function test_a_scheduled_meeting_cannot_be_joined_before_its_window_and_the_host_gets_a_distinct_slot(): void
    {
        $this->fakeZoom();
        [$provider, $student, $c] = $this->chat();
        $at = now()->addDays(3)->toIso8601String();
        $m = $this->actingAs($provider)->postJson("/api/v1/conversations/{$c->id}/meetings", ['mode' => 'scheduled', 'scheduled_at' => $at, 'duration_minutes' => 30])->assertCreated();
        $this->assertSame('scheduled', $m->json('data.meeting.status'));
        $this->actingAs($student)->postJson('/api/v1/zoom-meetings/'.$m->json('data.meeting.id').'/join')->assertStatus(422)->assertJsonPath('code', 'ZOOM_TOO_EARLY');

        // only one Zoom host: an overlapping meeting is refused (a host runs one meeting at a time)
        $other = $this->chat();
        $this->actingAs($other[0])->postJson("/api/v1/conversations/{$other[2]->id}/meetings", ['mode' => 'scheduled', 'scheduled_at' => now()->addDays(3)->addMinutes(10)->toIso8601String(), 'duration_minutes' => 30])
            ->assertStatus(422)->assertJsonPath('code', 'ZOOM_NO_HOST_AVAILABLE');
        $this->assertSame(1, $this->zoomPosts());

        // a second licensed host makes the same time possible
        $this->configureZoom('host1@example.com,host2@example.com');
        $this->actingAs($other[0])->postJson("/api/v1/conversations/{$other[2]->id}/meetings", ['mode' => 'scheduled', 'scheduled_at' => now()->addDays(3)->addMinutes(10)->toIso8601String(), 'duration_minutes' => 30])->assertCreated();
        $this->assertSame(['host1@example.com', 'host2@example.com'], ZoomMeeting::orderBy('id')->get()->map(fn ($x) => $x->getRawOriginal('host_email'))->all());
    }

    public function test_duration_is_limited_and_past_times_are_refused(): void
    {
        $this->fakeZoom();
        [$provider, , $c] = $this->chat();
        $this->actingAs($provider)->postJson("/api/v1/conversations/{$c->id}/meetings", ['mode' => 'scheduled', 'scheduled_at' => now()->addDay()->toIso8601String(), 'duration_minutes' => 120])->assertStatus(422)->assertJsonValidationErrors('duration_minutes');
        $this->actingAs($provider)->postJson("/api/v1/conversations/{$c->id}/meetings", ['mode' => 'scheduled', 'scheduled_at' => now()->subDay()->toIso8601String()])->assertStatus(422)->assertJsonValidationErrors('scheduled_at');
        $this->assertSame(0, $this->zoomPosts());
    }

    public function test_a_meeting_for_a_booking_uses_its_time_and_updates_the_session_and_only_for_own_upcoming_bookings(): void
    {
        Queue::fake();
        $this->fakeZoom();
        [$provider, $student, $c, $profile] = $this->chat();
        $session = MentorSession::create(['mentor_profile_id' => $profile->id, 'mentor_id' => $provider->id, 'student_id' => $student->id, 'type' => 'zoom', 'status' => 'upcoming',
            'scheduled_at' => now()->addDays(2), 'duration_minutes' => 45, 'price_cents' => 2000, 'payment_status' => 'unpaid', 'timezone' => 'UTC']);
        $otherSession = MentorSession::create(['mentor_profile_id' => $profile->id, 'mentor_id' => $provider->id, 'student_id' => $this->user('student')->id, 'type' => 'zoom', 'status' => 'upcoming',
            'scheduled_at' => now()->addDays(2)->addHours(5), 'duration_minutes' => 45, 'price_cents' => 2000, 'payment_status' => 'unpaid', 'timezone' => 'UTC']);
        $pending = MentorSession::create(['mentor_profile_id' => $profile->id, 'mentor_id' => $provider->id, 'student_id' => $student->id, 'type' => 'zoom', 'status' => 'pending',
            'scheduled_at' => now()->addDays(5), 'duration_minutes' => 30, 'price_cents' => 2000, 'payment_status' => 'unpaid', 'timezone' => 'UTC']);

        $this->actingAs($provider)->postJson("/api/v1/conversations/{$c->id}/meetings", ['session_id' => $otherSession->id])->assertStatus(422);
        $this->actingAs($provider)->postJson("/api/v1/conversations/{$c->id}/meetings", ['session_id' => $pending->id])->assertStatus(422);
        $res = $this->actingAs($provider)->postJson("/api/v1/conversations/{$c->id}/meetings", ['session_id' => $session->id, 'duration_minutes' => 15])->assertCreated();
        $this->assertSame(45, $res->json('data.meeting.duration_minutes'), 'the booking decides time and length');
        $this->assertStringContainsString('zoom.us/j/', (string) $session->fresh()->meeting_url);
        Queue::assertPushed(SyncSessionToCalendarJob::class);
        $again = $this->actingAs($provider)->postJson("/api/v1/conversations/{$c->id}/meetings", ['session_id' => $session->id])->assertOk();
        $this->assertTrue($again->json('data.duplicate'));
        $this->assertSame(1, $this->zoomPosts());

        // cancelling frees the booking's link and the card
        $this->actingAs($student)->postJson('/api/v1/zoom-meetings/'.$res->json('data.meeting.id').'/cancel', ['reason' => 'sick'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertNull($session->fresh()->meeting_url);
        $this->actingAs($student)->postJson('/api/v1/zoom-meetings/'.$res->json('data.meeting.id').'/join')->assertStatus(422);
        Http::assertSent(fn ($r) => $r->method() === 'DELETE');
    }

    public function test_request_approval_creates_the_real_meeting_and_decline_closes_it(): void
    {
        $this->fakeZoom();
        [$provider, $student, $c] = $this->chat();
        $when = now()->addDays(2)->toIso8601String();
        $req = $this->actingAs($student)->postJson("/api/v1/conversations/{$c->id}/meetings", ['scheduled_at' => $when, 'topic' => 'Exam prep'])->assertCreated()->json('data.meeting.id');
        $this->actingAs($student)->postJson("/api/v1/zoom-meetings/{$req}/approve")->assertForbidden();
        $this->actingAs($provider)->postJson("/api/v1/zoom-meetings/{$req}/approve")->assertOk()->assertJsonPath('data.meeting.status', 'scheduled');
        $this->actingAs($provider)->postJson("/api/v1/zoom-meetings/{$req}/approve")->assertStatus(422);
        $this->assertSame(1, $this->zoomPosts());

        $req2 = $this->actingAs($student)->postJson("/api/v1/conversations/{$c->id}/meetings", ['scheduled_at' => now()->addDays(4)->toIso8601String()])->assertCreated()->json('data.meeting.id');
        $this->actingAs($provider)->postJson("/api/v1/zoom-meetings/{$req2}/decline", ['reason' => 'busy'])->assertOk()->assertJsonPath('data.status', 'declined');
        $this->assertSame(1, $this->zoomPosts());
    }

    public function test_provider_can_reschedule_a_free_meeting_and_the_student_is_told(): void
    {
        $this->fakeZoom();
        [$provider, $student, $c] = $this->chat();
        $m = $this->actingAs($provider)->postJson("/api/v1/conversations/{$c->id}/meetings", ['mode' => 'scheduled', 'scheduled_at' => now()->addDays(2)->toIso8601String()])->assertCreated()->json('data.meeting.id');
        $new = now()->addDays(3)->setMicroseconds(0);
        $this->actingAs($student)->postJson("/api/v1/zoom-meetings/{$m}/reschedule", ['scheduled_at' => $new->toIso8601String()])->assertForbidden();
        $this->actingAs($provider)->postJson("/api/v1/zoom-meetings/{$m}/reschedule", ['scheduled_at' => $new->toIso8601String()])->assertOk();
        $this->assertSame($new->timestamp, ZoomMeeting::first()->scheduled_at->timestamp);
        Http::assertSent(fn ($r) => $r->method() === 'PATCH');
        $this->assertDatabaseHas('notifications', ['user_id' => $student->id, 'type' => 'meeting.rescheduled']);
    }

    public function test_standalone_meetings_appear_on_both_calendars_and_reminders_are_sent_once(): void
    {
        $this->fakeZoom();
        [$provider, $student, $c] = $this->chat();
        $at = now()->addMinutes(10)->setMicroseconds(0);
        $this->actingAs($provider)->postJson("/api/v1/conversations/{$c->id}/meetings", ['mode' => 'scheduled', 'scheduled_at' => $at->toIso8601String(), 'topic' => 'Viva prep'])->assertCreated();

        foreach ([$provider, $student] as $who) {
            $items = $this->actingAs($who)->getJson('/api/v1/calendar/items?start='.now()->toDateString().'&end='.now()->addDay()->toDateString())->assertOk()->json('data');
            $zoom = collect($items)->firstWhere('session_type', 'zoom');
            $this->assertSame('Viva prep', $zoom['title']);
        }

        $job = new \App\Jobs\DispatchZoomMeetingRemindersJob();
        $job->handle(app(\App\Services\NotificationService::class));
        $job->handle(app(\App\Services\NotificationService::class));
        $this->assertSame(1, \DB::table('notifications')->where('user_id', $student->id)->where('type', 'meeting.reminder')->count());
        $this->assertSame(1, \DB::table('notifications')->where('user_id', $provider->id)->where('type', 'meeting.reminder')->count());

        // cancelled meetings are never reminded
        $this->actingAs($provider)->postJson('/api/v1/zoom-meetings/'.ZoomMeeting::first()->public_id.'/cancel')->assertOk();
        ZoomMeeting::query()->update(['reminded_15m_at' => null, 'reminded_24h_at' => null]);
        $job->handle(app(\App\Services\NotificationService::class));
        $this->assertSame(1, \DB::table('notifications')->where('user_id', $student->id)->where('type', 'meeting.reminder')->count());
    }
}
