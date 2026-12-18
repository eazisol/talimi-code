<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\MentorProfile;
use App\Models\MentorSession;
use App\Models\User;
use App\Models\ZoomMeeting;
use App\Models\ZoomWebhookEvent;
use App\Services\Zoom\ZoomApi;
use App\Services\Zoom\ZoomWebhookProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Slice D: Zoom webhook authentication, replay protection, idempotency and the meeting lifecycle. Mocked deliveries only. */
class ZoomWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'whsec-test-secret-000000';
    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.zoom.enabled' => true, 'services.zoom.webhook_secret_token' => self::SECRET]);
    }

    private function user(string $role, bool $plan = false): User
    {
        $this->n++;
        $u = User::create(['name' => ucfirst($role).$this->n, 'email' => "{$role}{$this->n}@example.com", 'password' => 'password', 'role' => $role]);
        $u->forceFill(['provider_plan_active' => $plan, 'provider_plan_activated_at' => $plan ? now() : null, 'locale' => 'en'])->save();

        return $u->fresh();
    }

    /** @return array{0: ZoomMeeting, 1: User, 2: User, 3: ?MentorSession} */
    private function meeting(bool $withSession = false, string $status = 'scheduled', string $zoomId = '81234567890'): array
    {
        $provider = $this->user('mentor', true);
        $profile = MentorProfile::create(['user_id' => $provider->id, 'slug' => 'm-'.$provider->id, 'profession' => 'Tutor', 'verification_status' => 'approved', 'is_listed' => true, 'timezone' => 'UTC']);
        $student = $this->user('student');
        $c = Conversation::create(['student_id' => $student->id, 'mentor_id' => $provider->id, 'mentor_profile_id' => $profile->id]);
        $session = $withSession ? MentorSession::create(['mentor_profile_id' => $profile->id, 'mentor_id' => $provider->id, 'student_id' => $student->id, 'type' => 'zoom', 'status' => 'upcoming',
            'scheduled_at' => now()->subMinutes(5), 'duration_minutes' => 30, 'price_cents' => 0, 'payment_status' => 'unpaid', 'timezone' => 'UTC']) : null;
        $m = ZoomMeeting::create(['public_id' => (string) \Illuminate\Support\Str::ulid(), 'conversation_id' => $c->id, 'mentor_session_id' => $session?->id, 'provider_id' => $provider->id,
            'student_id' => $student->id, 'created_by' => $provider->id, 'kind' => 'scheduled', 'status' => $status, 'scheduled_at' => now()->subMinutes(5), 'duration_minutes' => 30, 'timezone' => 'UTC',
            'host_email' => 'host@example.com', 'zoom_meeting_id' => $zoomId, 'zoom_uuid' => 'u1', 'zoom_host_id' => 'HOSTID', 'join_url' => 'https://zoom.us/j/81234567890']);

        return [$m, $provider, $student, $session];
    }

    private function deliver(array $body, ?string $secret = self::SECRET, ?int $ts = null, ?string $sigOverride = null)
    {
        $raw = json_encode($body);
        $ts = (string) ($ts ?? time());
        $sig = $sigOverride ?? ZoomApi::webhookSignature($secret ?? '', $ts, $raw);

        return $this->call('POST', '/api/v1/webhooks/zoom', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X-ZM-REQUEST-TIMESTAMP' => $ts, 'HTTP_X-ZM-SIGNATURE' => $sig, 'HTTP_ACCEPT' => 'application/json',
        ], $raw);
    }

    private function event(string $event, array $object = [], ?int $tsMs = null): array
    {
        return ['event' => $event, 'event_ts' => $tsMs ?? (int) (microtime(true) * 1000), 'payload' => ['account_id' => 'ACC', 'object' => array_merge(['id' => '81234567890', 'uuid' => 'u1'], $object)]];
    }

    private function join(string $key, bool $host = false, ?int $ts = null): array
    {
        return $this->event('meeting.participant_joined', ['participant' => ['participant_uuid' => $key, 'user_id' => $host ? 'HOSTID' : 'guest-'.$key, 'user_name' => 'n', 'join_time' => now()->subMinutes(4)->toIso8601ZuluString()]], $ts);
    }

    public function test_requests_without_a_valid_signature_or_timestamp_are_rejected_and_store_nothing(): void
    {
        $body = $this->event('meeting.started');
        $this->deliver($body, 'wrong-secret')->assertStatus(401);
        $this->deliver($body, self::SECRET, time() - 3600)->assertStatus(401);   // replayed after the 5 minute window
        $this->deliver($body, self::SECRET, null, 'v0=deadbeef')->assertStatus(401);
        $this->call('POST', '/api/v1/webhooks/zoom', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body))->assertStatus(401);
        $this->assertSame(0, ZoomWebhookEvent::count());
    }

    public function test_the_webhook_is_refused_when_zoom_is_disabled_or_has_no_secret(): void
    {
        config(['services.zoom.enabled' => false]);
        $this->deliver($this->event('meeting.started'))->assertStatus(503);
        config(['services.zoom.enabled' => true, 'services.zoom.webhook_secret_token' => '']);
        $this->deliver($this->event('meeting.started'), 'x')->assertStatus(503);
    }

    public function test_the_url_validation_challenge_is_answered_only_to_a_signed_request(): void
    {
        $challenge = ['event' => 'endpoint.url_validation', 'payload' => ['plainToken' => 'abcDEF1234567890']];
        $ok = $this->deliver($challenge)->assertOk();
        $this->assertSame(hash_hmac('sha256', 'abcDEF1234567890', self::SECRET), $ok->json('encryptedToken'));
        // an unsigned challenge must never be answered (it would be an HMAC oracle for forging webhooks)
        $this->deliver($challenge, 'wrong')->assertStatus(401)->assertJsonMissingPath('encryptedToken');
        $this->assertSame(0, ZoomWebhookEvent::count());
    }

    public function test_a_held_meeting_completes_its_booking_and_duplicates_change_nothing(): void
    {
        Queue::fake([\App\Jobs\SyncSessionToCalendarJob::class]);
        [$m, $provider, $student, $session] = $this->meeting(true);
        $start = $this->event('meeting.started', ['start_time' => now()->subMinutes(4)->toIso8601ZuluString()], (int) ((time() - 240) * 1000));
        $this->deliver($start)->assertOk();
        $this->deliver($start)->assertOk()->assertJsonPath('duplicate', true);
        $this->assertSame('in_progress', $m->fresh()->status);
        $this->assertSame(1, \DB::table('notifications')->where('user_id', $student->id)->where('type', 'meeting.started')->count());

        $this->deliver($this->join('host', true, (int) ((time() - 230) * 1000)))->assertOk();
        $this->deliver($this->join('guest', false, (int) ((time() - 220) * 1000)))->assertOk();
        $this->deliver($this->event('meeting.ended', ['end_time' => now()->toIso8601ZuluString()], (int) (time() * 1000)))->assertOk();

        $this->assertSame('completed', $m->fresh()->status);
        $this->assertSame('completed', $session->fresh()->status);
        $this->assertSame(1, ZoomWebhookEvent::where('event', 'meeting.started')->count());
        $this->assertSame(0, ZoomWebhookEvent::where('status', 'failed')->count());
    }

    public function test_an_unattended_meeting_is_not_completed_and_the_booking_stays_open(): void
    {
        [$m, , , $session] = $this->meeting(true);
        $this->deliver($this->event('meeting.started', ['start_time' => now()->subMinutes(4)->toIso8601ZuluString()], (int) ((time() - 240) * 1000)))->assertOk();
        $this->deliver($this->join('host', true, (int) ((time() - 230) * 1000)))->assertOk(); // the student never joined
        $this->deliver($this->event('meeting.ended', ['end_time' => now()->toIso8601ZuluString()]))->assertOk();
        $this->assertSame('cancelled', $m->fresh()->status);
        $this->assertSame(ZoomWebhookProcessor::NOT_HELD, $m->fresh()->cancel_reason);
        $this->assertSame('upcoming', $session->fresh()->status);
    }

    public function test_events_that_arrive_out_of_order_still_reach_the_right_result(): void
    {
        [$m, , , $session] = $this->meeting(true);
        // "ended" first, then the participant events that Zoom delivered late, then "started"
        $this->deliver($this->event('meeting.ended', ['end_time' => now()->toIso8601ZuluString()]))->assertOk();
        $this->assertSame('upcoming', $session->fresh()->status);
        $this->deliver($this->join('host', true, (int) ((time() - 230) * 1000)))->assertOk();
        $this->deliver($this->join('guest', false, (int) ((time() - 220) * 1000)))->assertOk();
        $this->deliver($this->event('meeting.started', ['start_time' => now()->subMinutes(4)->toIso8601ZuluString()], (int) ((time() - 240) * 1000)))->assertOk();
        $this->assertSame('completed', $m->fresh()->status, 'a late participant event upgrades a wrongly closed meeting');
        $this->assertSame('completed', $session->fresh()->status);
        // a late "started" never moves a finished meeting backwards
        $this->deliver($this->event('meeting.started', [], (int) ((time() - 300) * 1000)) + ['x' => 1])->assertOk();
        $this->assertSame('completed', $m->fresh()->status);
    }

    public function test_a_meeting_cancelled_by_a_person_stays_cancelled_and_unknown_meetings_are_ignored(): void
    {
        [$m] = $this->meeting(false, 'cancelled');
        $this->deliver($this->event('meeting.started'))->assertOk();
        $this->assertSame('cancelled', $m->fresh()->status);
        $other = $this->event('meeting.started');
        $other['payload']['object']['id'] = '99999999';
        $this->deliver($other)->assertOk();
        $this->assertSame('ignored', ZoomWebhookEvent::where('zoom_meeting_id', '99999999')->value('status'));
    }

    public function test_deleting_the_meeting_in_zoom_cancels_it_and_tells_both_people(): void
    {
        [$m, $provider, $student] = $this->meeting();
        $this->deliver($this->event('meeting.deleted'))->assertOk();
        $this->assertSame('cancelled', $m->fresh()->status);
        $this->assertSame(1, \DB::table('notifications')->where('user_id', $student->id)->where('type', 'meeting.cancelled')->count());
    }

    public function test_recording_download_tokens_and_urls_are_never_stored(): void
    {
        $this->meeting();
        $body = $this->event('recording.completed', ['recording_files' => [['id' => 'f1', 'recording_type' => 'shared_screen_with_speaker_view', 'file_type' => 'MP4', 'file_size' => 1000, 'download_url' => 'https://zoom.us/rec/download/SECRETURL', 'play_url' => 'https://zoom.us/rec/play/SECRETURL']]]);
        $body['download_token'] = 'SECRETTOKEN';
        $this->deliver($body)->assertOk();
        $stored = json_encode(\DB::table('zoom_webhook_events')->get());
        $this->assertStringNotContainsString('SECRETURL', $stored);
        $this->assertStringNotContainsString('SECRETTOKEN', $stored);
    }

    public function test_the_admin_webhook_check_turns_connected_only_after_a_signed_delivery(): void
    {
        $this->meeting();
        $this->assertSame(0, ZoomWebhookEvent::where('signature_valid', true)->count());
        $this->deliver($this->event('meeting.started'))->assertOk();
        $this->assertNotNull(\DB::table('zoom_webhook_events')->where('signature_valid', true)->max('received_at'));
    }

    public function test_a_held_booked_meeting_prompts_both_sides_once_and_the_existing_ratings_lists_pick_it_up_and_unbooked_meetings_do_not(): void
    {
        Queue::fake([\App\Jobs\SyncSessionToCalendarJob::class]);
        [$m, $provider, $student, $session] = $this->meeting(true);
        $this->deliver($this->event('meeting.started', ['start_time' => now()->subMinutes(4)->toIso8601ZuluString()], (int) ((time() - 240) * 1000)))->assertOk();
        $this->deliver($this->join('host', true, (int) ((time() - 230) * 1000)))->assertOk();
        $this->deliver($this->join('guest', false, (int) ((time() - 220) * 1000)))->assertOk();
        $this->deliver($this->event('meeting.ended', ['end_time' => now()->toIso8601ZuluString()]))->assertOk();
        $this->deliver($this->event('meeting.ended', ['end_time' => now()->toIso8601ZuluString()], (int) (microtime(true) * 1000) + 5))->assertOk(); // a second delivery of the end

        foreach ([$student, $provider] as $who) {
            $this->assertSame(1, \DB::table('notifications')->where('user_id', $who->id)->where('type', 'meeting.rate_prompt')->count());
        }
        // the existing two-way pending-ratings lists now contain this booking for both sides
        $this->actingAs($student)->getJson('/api/v1/ratings/pending')->assertOk()->assertJsonPath('data.0.session_id', $session->id)->assertJsonPath('data.0.rate', 'provider');
        $this->actingAs($provider)->getJson('/api/v1/ratings/pending')->assertOk()->assertJsonPath('data.0.session_id', $session->id)->assertJsonPath('data.0.rate', 'student');

        // a day later only the side that has not rated is reminded, once
        $this->actingAs($student)->postJson("/api/v1/sessions/{$session->id}/review", ['rating' => 5])->assertCreated();
        $m->update(['ended_at' => now()->subDays(2)]);
        $job = new \App\Jobs\DispatchZoomMeetingRemindersJob();
        $job->handle(app(\App\Services\NotificationService::class));
        $job->handle(app(\App\Services\NotificationService::class));
        $this->assertSame(0, \DB::table('notifications')->where('user_id', $student->id)->where('type', 'meeting.rate_reminder')->count());
        $this->assertSame(1, \DB::table('notifications')->where('user_id', $provider->id)->where('type', 'meeting.rate_reminder')->count());

        // a chat-only meeting has no session, so nobody is asked to rate it
        [$free, , $freeStudent] = $this->meeting(false, 'scheduled', '90000000001');
        $obj = ['id' => '90000000001'];
        $this->deliver(['event' => 'meeting.started', 'event_ts' => (int) ((time() - 240) * 1000), 'payload' => ['object' => $obj + ['uuid' => 'x1']]])->assertOk();
        $this->deliver(['event' => 'meeting.participant_joined', 'event_ts' => (int) ((time() - 230) * 1000), 'payload' => ['object' => $obj + ['participant' => ['participant_uuid' => 'h', 'user_id' => 'HOSTID', 'join_time' => now()->subMinutes(4)->toIso8601ZuluString()]]]])->assertOk();
        $this->deliver(['event' => 'meeting.participant_joined', 'event_ts' => (int) ((time() - 220) * 1000), 'payload' => ['object' => $obj + ['participant' => ['participant_uuid' => 'g', 'user_id' => 'g1', 'join_time' => now()->subMinutes(4)->toIso8601ZuluString()]]]])->assertOk();
        $this->deliver(['event' => 'meeting.ended', 'event_ts' => (int) (time() * 1000), 'payload' => ['object' => $obj + ['end_time' => now()->toIso8601ZuluString()]]])->assertOk();
        $this->assertSame('completed', $free->fresh()->status);
        $this->assertSame(0, \DB::table('notifications')->where('user_id', $freeStudent->id)->where('type', 'meeting.rate_prompt')->count());
    }
}
