<?php

namespace Tests\Feature;

use App\Integrations\Security\EndpointGuard;
use App\Models\Conversation;
use App\Models\MentorProfile;
use App\Models\User;
use App\Models\ZoomMeeting;
use App\Models\ZoomRecording;
use App\Services\Zoom\ZoomApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Slice E: recording consent, blocking, private-by-default sharing, revocation and secure streaming. Mocked Zoom only. */
class ZoomRecordingTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'whsec-test-secret-000000';
    private int $n = 0;
    private int $meetings = 0;

    protected function setUp(): void
    {
        parent::setUp();
        EndpointGuard::$resolver = fn (string $host) => ['93.184.216.34'];
        Cache::flush();
        config(['services.zoom.enabled' => true, 'services.zoom.account_id' => 'acct_000000', 'services.zoom.client_id' => 'client_000000', 'services.zoom.client_secret' => 'secret-000000',
            'services.zoom.host_emails' => 'host@example.com', 'services.zoom.webhook_secret_token' => self::SECRET, 'services.zoom.recording_enabled' => true]);
        $this->fakeZoom();
    }

    protected function tearDown(): void
    {
        EndpointGuard::$resolver = null;
        parent::tearDown();
    }

    private function fakeZoom(int $patchStatus = 204, bool $shareUrl = false): void
    {
        Http::swap(new Factory());
        Http::fake([
            'zoom.us/oauth/token*' => Http::response(['access_token' => 'zoom-token-secret', 'expires_in' => 3600, 'scope' => 'x'], 200),
            'api.zoom.us/v2/meetings/*/recordings' => Http::response(['recording_files' => [['id' => 'f1', 'file_type' => 'MP4', 'download_url' => 'https://zoom.us/rec/download/SECRETDOWNLOAD']]] + ($shareUrl ? ['share_url' => 'https://zoom.us/rec/share/PUBLIC'] : []), 200),
            'api.zoom.us/v2/meetings/*' => Http::response('', $patchStatus),
            'zoom.us/rec/download/*' => Http::response('MP4-BYTES-0123456789', 200, ['Content-Type' => 'video/mp4']),
        ]);
    }

    private function user(string $role, bool $plan = false): User
    {
        $this->n++;
        $u = User::create(['name' => ucfirst($role).$this->n, 'email' => "{$role}{$this->n}@example.com", 'password' => 'password', 'role' => $role]);
        $u->forceFill(['provider_plan_active' => $plan, 'provider_plan_activated_at' => $plan ? now() : null, 'locale' => 'en'])->save();

        return $u->fresh();
    }

    /** @return array{0: ZoomMeeting, 1: User, 2: User} */
    private function meeting(string $status = 'scheduled'): array
    {
        $provider = $this->user('mentor', true);
        $profile = MentorProfile::create(['user_id' => $provider->id, 'slug' => 'm-'.$provider->id, 'profession' => 'Tutor', 'verification_status' => 'approved', 'is_listed' => true, 'timezone' => 'UTC']);
        $student = $this->user('student');
        $c = Conversation::create(['student_id' => $student->id, 'mentor_id' => $provider->id, 'mentor_profile_id' => $profile->id]);
        $m = ZoomMeeting::create(['public_id' => (string) \Illuminate\Support\Str::ulid(), 'conversation_id' => $c->id, 'provider_id' => $provider->id, 'student_id' => $student->id, 'created_by' => $provider->id,
            'kind' => 'scheduled', 'status' => $status, 'scheduled_at' => now()->addHour(), 'duration_minutes' => 30, 'timezone' => 'UTC', 'host_email' => 'host@example.com',
            'zoom_meeting_id' => $this->meetings++ === 0 ? '81234567890' : '8999'.$this->n, 'zoom_uuid' => 'uuid1', 'zoom_host_id' => 'HOSTID', 'join_url' => 'https://zoom.us/j/81234567890']);

        return [$m, $provider, $student];
    }

    private function webhook(string $event, array $object = []): void
    {
        $raw = json_encode(['event' => $event, 'event_ts' => (int) (microtime(true) * 1000) + random_int(1, 99999), 'payload' => ['account_id' => 'A', 'object' => array_merge(['id' => '81234567890', 'uuid' => 'uuid1'], $object)]]);
        $ts = (string) time();
        $this->call('POST', '/api/v1/webhooks/zoom', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X-ZM-REQUEST-TIMESTAMP' => $ts,
            'HTTP_X-ZM-SIGNATURE' => ZoomApi::webhookSignature(self::SECRET, $ts, $raw), 'HTTP_ACCEPT' => 'application/json'], $raw)->assertOk();
    }

    private function completedFiles(): array
    {
        return ['recording_files' => [['id' => 'f1', 'recording_type' => 'shared_screen_with_speaker_view', 'file_type' => 'MP4', 'file_size' => 2048, 'status' => 'completed', 'recording_start' => now()->toIso8601ZuluString()]]];
    }

    private function consented(): array
    {
        [$m, $provider, $student] = $this->meeting();
        $this->actingAs($provider)->postJson("/api/v1/zoom-meetings/{$m->public_id}/recording/request-consent")->assertOk();
        $this->actingAs($student)->postJson("/api/v1/zoom-meetings/{$m->public_id}/recording/consent", ['decision' => 'grant'])->assertOk();

        return [$m->fresh(), $provider, $student];
    }

    public function test_only_the_provider_can_ask_and_only_when_recording_is_enabled_and_zoom_is_not_touched_until_consent(): void
    {
        [$m, $provider, $student] = $this->meeting();
        $this->actingAs($student)->postJson("/api/v1/zoom-meetings/{$m->public_id}/recording/request-consent")->assertForbidden();
        config(['services.zoom.recording_enabled' => false]);
        $this->actingAs($provider)->postJson("/api/v1/zoom-meetings/{$m->public_id}/recording/request-consent")->assertStatus(422)->assertJsonPath('code', 'ZOOM_RECORDING_DISABLED');
        config(['services.zoom.recording_enabled' => true]);
        $this->actingAs($provider)->postJson("/api/v1/zoom-meetings/{$m->public_id}/recording/request-consent")->assertOk()->assertJsonPath('data.consent', 'requested');
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH'); // asking never switches recording on
        $this->assertDatabaseHas('notifications', ['user_id' => $student->id, 'type' => 'meeting.recording_requested']);
        $this->actingAs($student)->postJson("/api/v1/zoom-meetings/{$m->public_id}/recording/consent", ['decision' => 'grant'])->assertOk()->assertJsonPath('data.consent', 'granted');
        Http::assertSent(fn ($r) => $r->method() === 'PATCH' && ($r->data()['settings']['auto_recording'] ?? null) === 'cloud');
    }

    public function test_a_refusal_never_turns_recording_on_and_a_zoom_failure_leaves_consent_unchanged(): void
    {
        [$m, $provider, $student] = $this->meeting();
        $this->actingAs($provider)->postJson("/api/v1/zoom-meetings/{$m->public_id}/recording/request-consent")->assertOk();
        $this->actingAs($student)->postJson("/api/v1/zoom-meetings/{$m->public_id}/recording/consent", ['decision' => 'deny'])->assertOk()->assertJsonPath('data.consent', 'denied');
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH' && ($r->data()['settings']['auto_recording'] ?? null) === 'cloud');

        [$m2, $p2, $s2] = $this->meeting();
        $this->actingAs($p2)->postJson("/api/v1/zoom-meetings/{$m2->public_id}/recording/request-consent")->assertOk();
        $this->fakeZoom(500);
        $this->actingAs($s2)->postJson("/api/v1/zoom-meetings/{$m2->public_id}/recording/consent", ['decision' => 'grant'])->assertStatus(502);
        $this->assertSame('requested', $m2->fresh()->recording_consent);
        // a stranger and the provider cannot answer for the student
        $this->actingAs($p2)->postJson("/api/v1/zoom-meetings/{$m2->public_id}/recording/consent", ['decision' => 'grant'])->assertForbidden();
        $this->actingAs($this->user('student'))->postJson("/api/v1/zoom-meetings/{$m2->public_id}/recording/consent", ['decision' => 'grant'])->assertForbidden();
    }

    public function test_a_recording_made_without_consent_is_blocked_hidden_and_cannot_be_shared_or_streamed(): void
    {
        [$m, $provider, $student] = $this->meeting('in_progress');
        $this->webhook('recording.completed', $this->completedFiles());
        $this->assertSame('blocked', $m->fresh()->recording_status);
        $this->assertSame(0, ZoomRecording::count());
        $this->assertDatabaseHas('notifications', ['user_id' => $provider->id, 'type' => 'meeting.recording_blocked']);
        $this->actingAs($provider)->getJson("/api/v1/zoom-meetings/{$m->public_id}/recording")->assertOk()->assertJsonPath('data.files', []);
        $this->actingAs($provider)->postJson("/api/v1/zoom-meetings/{$m->public_id}/recording/share")->assertStatus(422);
    }

    public function test_a_consented_recording_is_private_until_shared_then_streams_through_talimi_without_any_zoom_link(): void
    {
        [$m, $provider, $student] = $this->consented();
        $this->webhook('recording.started');
        $this->assertSame('recording', $m->fresh()->recording_status);
        $this->webhook('meeting.ended', ['end_time' => now()->toIso8601ZuluString()]);
        $this->webhook('recording.completed', $this->completedFiles());
        $this->assertSame('available', $m->fresh()->recording_status);
        $this->assertDatabaseHas('notifications', ['user_id' => $provider->id, 'type' => 'meeting.recording_ready']);

        // private by default
        $asStudent = $this->actingAs($student)->getJson("/api/v1/zoom-meetings/{$m->public_id}/recording")->assertOk();
        $this->assertSame([], $asStudent->json('data.files'));
        $file = $m->recordings()->first();
        $this->actingAs($student)->getJson("/api/v1/zoom-meetings/{$m->public_id}/recording/files/{$file->id}/link")->assertForbidden();

        // the provider can play it
        $link = $this->actingAs($provider)->getJson("/api/v1/zoom-meetings/{$m->public_id}/recording/files/{$file->id}/link")->assertOk();
        $this->assertStringNotContainsString('zoom', strtolower(parse_url($link->json('data.url'), PHP_URL_HOST) ?? ''));
        $stream = $this->get($link->json('data.url'))->assertOk();
        $this->assertSame('MP4-BYTES-0123456789', $stream->streamedContent());
        $this->assertStringContainsString('no-store', $stream->headers->get('Cache-Control'));

        // share -> the student sees the file list and can play
        $this->actingAs($provider)->postJson("/api/v1/zoom-meetings/{$m->public_id}/recording/share")->assertOk()->assertJsonPath('data.shared', true);
        $this->assertDatabaseHas('notifications', ['user_id' => $student->id, 'type' => 'meeting.recording_shared']);
        $seen = $this->actingAs($student)->getJson("/api/v1/zoom-meetings/{$m->public_id}/recording")->assertOk();
        $this->assertCount(1, $seen->json('data.files'));
        $studentLink = $this->actingAs($student)->getJson("/api/v1/zoom-meetings/{$m->public_id}/recording/files/{$file->id}/link")->assertOk()->json('data.url');
        $this->get($studentLink)->assertOk();

        // nothing Zoom-internal ever reaches the browser
        foreach ([$asStudent->getContent(), $seen->getContent(), $link->getContent()] as $body) {
            $this->assertStringNotContainsString('SECRETDOWNLOAD', $body);
            $this->assertStringNotContainsString('zoom-token-secret', $body);
        }

        // revoking closes access at once, even for a link that was already issued
        $this->actingAs($provider)->postJson("/api/v1/zoom-meetings/{$m->public_id}/recording/revoke")->assertOk()->assertJsonPath('data.shared', false);
        $this->get($studentLink)->assertForbidden();
        $this->actingAs($student)->getJson("/api/v1/zoom-meetings/{$m->public_id}/recording")->assertOk()->assertJsonPath('data.files', []);
        $this->get($link->json('data.url'))->assertOk(); // the provider keeps access
    }

    public function test_signed_links_cannot_be_tampered_with_or_used_by_someone_else(): void
    {
        [$m, $provider, $student] = $this->consented();
        $this->webhook('recording.completed', $this->completedFiles());
        $file = $m->recordings()->first();
        $this->actingAs($provider)->postJson("/api/v1/zoom-meetings/{$m->public_id}/recording/share")->assertOk();
        $url = $this->actingAs($student)->getJson("/api/v1/zoom-meetings/{$m->public_id}/recording/files/{$file->id}/link")->json('data.url');
        $this->get(preg_replace('/u=\d+/', 'u='.$provider->id, $url))->assertForbidden();   // changing the person breaks the signature
        $this->get($url.'&x=1')->assertForbidden();
        $outsider = $this->user('student');
        $this->actingAs($outsider)->getJson("/api/v1/zoom-meetings/{$m->public_id}/recording")->assertForbidden();
        $this->actingAs($outsider)->getJson("/api/v1/zoom-meetings/{$m->public_id}/recording/files/{$file->id}/link")->assertForbidden();
    }

    public function test_withdrawing_consent_blocks_an_existing_recording_and_unshares_it(): void
    {
        [$m, $provider, $student] = $this->consented();
        $this->webhook('recording.completed', $this->completedFiles());
        $this->actingAs($provider)->postJson("/api/v1/zoom-meetings/{$m->public_id}/recording/share")->assertOk();
        $this->actingAs($student)->postJson("/api/v1/zoom-meetings/{$m->public_id}/recording/consent", ['decision' => 'withdraw'])->assertOk();
        $this->assertSame('blocked', $m->fresh()->recording_status);
        $file = $m->recordings()->first();
        $this->actingAs($provider)->getJson("/api/v1/zoom-meetings/{$m->public_id}/recording/files/{$file->id}/link")->assertForbidden();
        $this->actingAs($student)->getJson("/api/v1/zoom-meetings/{$m->public_id}/recording")->assertOk()->assertJsonPath('data.files', []);
    }

    public function test_deleting_the_recording_in_zoom_marks_it_removed_and_a_zoom_share_link_warns_the_provider(): void
    {
        $this->fakeZoom(204, true);
        [$m, $provider] = $this->consented();
        $this->webhook('recording.completed', $this->completedFiles());
        $this->actingAs($provider)->getJson("/api/v1/zoom-meetings/{$m->public_id}/recording")->assertOk()->assertJsonPath('data.external_share_warning', true);
        $this->webhook('recording.deleted');
        $this->assertSame('removed', $m->fresh()->recording_status);
        $this->assertSame('removed', $m->recordings()->first()->status);
    }
}
