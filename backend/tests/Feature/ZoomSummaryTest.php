<?php

namespace Tests\Feature;

use App\Exceptions\AiQuotaExhaustedException;
use App\Integrations\Security\EndpointGuard;
use App\Models\Conversation;
use App\Models\MentorProfile;
use App\Models\User;
use App\Models\ZoomMeeting;
use App\Models\ZoomMeetingSummary;
use App\Models\ZoomRecording;
use App\Services\AiService;
use App\Services\AiUsageRecorder;
use App\Services\Zoom\ZoomSummaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Slice F: AI meeting summaries (mocked AI + mocked Zoom): authorization, usage/cost attribution, quota, edit, independent sharing. */
class ZoomSummaryTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;
    private int $made = 0;

    protected function setUp(): void
    {
        parent::setUp();
        EndpointGuard::$resolver = fn (string $host) => ['93.184.216.34'];
        Cache::flush();
        config(['services.zoom.enabled' => true, 'services.zoom.account_id' => 'acct_000000', 'services.zoom.client_id' => 'client_000000', 'services.zoom.client_secret' => 'secret-000000', 'services.zoom.host_emails' => 'host@example.com']);
        Http::swap(new Factory());
        Http::fake([
            'zoom.us/oauth/token*' => Http::response(['access_token' => 'zoom-token-secret', 'expires_in' => 3600, 'scope' => 'x'], 200),
            'api.zoom.us/v2/meetings/*/recordings' => Http::response(['recording_files' => [['id' => 'tr1', 'file_type' => 'TRANSCRIPT', 'download_url' => 'https://zoom.us/rec/download/TRANSCRIPT']]], 200),
            'api.zoom.us/v2/meetings/*' => Http::response('', 204),
            'zoom.us/rec/download/*' => fn () => Http::response("WEBVTT\n\n1\n00:00:01.000 --> 00:00:04.000\nTutor: Today we cover derivatives and the chain rule in detail.\n\n2\n00:00:05.000 --> 00:00:09.000\nStudent: Can we do an example with sine functions please?\n", 200),
        ]);
    }

    protected function tearDown(): void
    {
        EndpointGuard::$resolver = null;
        parent::tearDown();
    }

    private function user(string $role, bool $plan = false): User
    {
        $this->n++;
        $u = User::create(['name' => ucfirst($role).$this->n, 'email' => "{$role}{$this->n}@example.com", 'password' => 'password', 'role' => $role]);
        $u->forceFill(['provider_plan_active' => $plan, 'provider_plan_activated_at' => $plan ? now() : null, 'locale' => 'en'])->save();

        return $u->fresh();
    }

    /** @return array{0: ZoomMeeting, 1: User, 2: User} */
    private function meeting(bool $authorized = true, bool $transcript = true): array
    {
        $provider = $this->user('mentor', true);
        $profile = MentorProfile::create(['user_id' => $provider->id, 'slug' => 'm-'.$provider->id, 'profession' => 'Tutor', 'verification_status' => 'approved', 'is_listed' => true, 'timezone' => 'UTC']);
        $student = $this->user('student');
        $c = Conversation::create(['student_id' => $student->id, 'mentor_id' => $provider->id, 'mentor_profile_id' => $profile->id]);
        $m = ZoomMeeting::create(['public_id' => (string) \Illuminate\Support\Str::ulid(), 'conversation_id' => $c->id, 'provider_id' => $provider->id, 'student_id' => $student->id, 'created_by' => $provider->id,
            'kind' => 'scheduled', 'status' => 'completed', 'scheduled_at' => now()->subHour(), 'duration_minutes' => 30, 'timezone' => 'UTC', 'host_email' => 'host@example.com',
            'zoom_meeting_id' => $this->made++ === 0 ? '81234567890' : '7000'.$this->n, 'zoom_uuid' => 'uuid1', 'zoom_host_id' => 'HOSTID', 'join_url' => 'https://zoom.us/j/1',
            'recording_consent' => $authorized ? 'granted' : 'none', 'recording_status' => $authorized ? 'available' : 'none']);
        if ($transcript) {
            ZoomRecording::create(['zoom_meeting_id' => $m->id, 'zoom_file_id' => 'tr1', 'file_type' => 'TRANSCRIPT', 'status' => 'available']);
        }

        return [$m, $provider, $student];
    }

    private function mockAi(string $answer = 'Topics covered: derivatives and the chain rule. Action items: practise sine examples.'): void
    {
        $this->mock(AiService::class, function ($mock) use ($answer) {
            $mock->shouldReceive('answerQuestion')->andReturnUsing(function (string $content, string $question) use ($answer) {
                $this->assertStringContainsString('chain rule', $content);
                $this->assertStringNotContainsString('WEBVTT', $content);   // cue numbers and timestamps are removed
                $this->assertStringNotContainsString('-->', $content);
                app(AiUsageRecorder::class)->record('gemini', 'gemini-test', 'answerQuestion', null, 120, ['input' => 800, 'output' => 150]);

                return $answer;
            });
        });
    }

    public function test_a_summary_is_refused_without_an_authorized_recording_or_without_a_transcript(): void
    {
        [$m, $provider] = $this->meeting(authorized: false);
        $this->actingAs($provider)->postJson("/api/v1/zoom-meetings/{$m->public_id}/summary/generate")->assertStatus(422)->assertJsonPath('code', 'SUMMARY_NOT_AUTHORIZED');
        $this->assertSame(0, ZoomMeetingSummary::count());

        [$m2, $p2] = $this->meeting(transcript: false);
        $this->mockAi();
        $this->actingAs($p2)->postJson("/api/v1/zoom-meetings/{$m2->public_id}/summary/generate")->assertStatus(202);
        $this->assertSame('failed', ZoomMeetingSummary::where('zoom_meeting_id', $m2->id)->value('status'));
        $this->assertSame('NO_TRANSCRIPT', ZoomMeetingSummary::where('zoom_meeting_id', $m2->id)->value('error_code'));
    }

    public function test_only_the_provider_can_generate_and_the_ai_usage_and_cost_are_recorded_for_the_meeting_summary_feature(): void
    {
        [$m, $provider, $student] = $this->meeting();
        \DB::table('ai_pricing_rates')->insert(['provider' => 'gemini', 'model' => 'gemini-test', 'unit' => 'input_token', 'price_micros_per_million' => 1_000_000, 'currency' => 'USD', 'status' => 'calculated', 'effective_from' => now()->subDay(), 'created_at' => now(), 'updated_at' => now()]);
        $this->mockAi();
        $this->actingAs($student)->postJson("/api/v1/zoom-meetings/{$m->public_id}/summary/generate")->assertForbidden();
        $this->actingAs($provider)->postJson("/api/v1/zoom-meetings/{$m->public_id}/summary/generate")->assertStatus(202);

        $s = ZoomMeetingSummary::first();
        $this->assertSame('ready', $s->status);
        $this->assertStringContainsString('chain rule', $s->summary_text);
        $this->assertStringNotContainsString('chain rule', (string) \DB::table('zoom_meeting_summaries')->value('summary_text'), 'stored encrypted');
        $row = \DB::table('ai_requests')->first();
        $this->assertSame('meeting_summary', $row->feature);
        $this->assertSame($provider->id, (int) $row->user_id);
        $this->assertSame(800, (int) $row->input_tokens);
        $this->assertNotNull($row->cost_micros, 'a rate exists, so the real cost is calculated');
        $this->assertDatabaseHas('notifications', ['user_id' => $provider->id, 'type' => 'meeting.summary_ready']);
        // the attribution never leaks into later AI calls
        app(AiUsageRecorder::class)->record('gemini', 'gemini-test', 'ask', null, 5, ['input' => 1, 'output' => 1]);
        $this->assertSame('ask', \DB::table('ai_requests')->orderByDesc('id')->value('feature'));
    }

    public function test_a_repeated_request_does_not_call_the_ai_twice(): void
    {
        [$m, $provider] = $this->meeting();
        $this->mockAi();
        $this->actingAs($provider)->postJson("/api/v1/zoom-meetings/{$m->public_id}/summary/generate")->assertStatus(202);
        $this->actingAs($provider)->postJson("/api/v1/zoom-meetings/{$m->public_id}/summary/generate")->assertStatus(202);
        $this->assertSame(1, \DB::table('ai_requests')->count());
    }

    public function test_quota_exhaustion_is_reported_never_retried_automatically_and_can_be_retried_by_the_provider(): void
    {
        [$m, $provider] = $this->meeting();
        $this->mock(AiService::class, fn ($mock) => $mock->shouldReceive('answerQuestion')->once()->andThrow(AiQuotaExhaustedException::make()));
        $this->actingAs($provider)->postJson("/api/v1/zoom-meetings/{$m->public_id}/summary/generate")->assertStatus(202);
        $state = $this->actingAs($provider)->getJson("/api/v1/zoom-meetings/{$m->public_id}/summary")->assertOk();
        $this->assertSame('quota', $state->json('data.status'));
        $this->assertSame('AI_QUOTA_EXHAUSTED', $state->json('data.error_code'));

        $this->app->forgetInstance(AiService::class);
        $this->mockAi();
        $this->actingAs($provider)->postJson("/api/v1/zoom-meetings/{$m->public_id}/summary/generate")->assertStatus(202);
        $this->assertSame('ready', ZoomMeetingSummary::first()->status, (string) ZoomMeetingSummary::first()->error_code);
    }

    public function test_summary_is_private_until_shared_independently_of_the_recording_and_revocation_hides_it(): void
    {
        [$m, $provider, $student] = $this->meeting();
        $this->mockAi();
        $this->actingAs($provider)->postJson("/api/v1/zoom-meetings/{$m->public_id}/summary/generate")->assertStatus(202);

        $private = $this->actingAs($student)->getJson("/api/v1/zoom-meetings/{$m->public_id}/summary")->assertOk();
        $this->assertSame('none', $private->json('data.status'));
        $this->assertNull($private->json('data.summary_text'));

        $this->actingAs($provider)->putJson("/api/v1/zoom-meetings/{$m->public_id}/summary", ['summary_text' => 'Edited by the tutor: derivatives practice for next week.'])->assertOk()->assertJsonPath('data.edited', true);
        $this->actingAs($provider)->postJson("/api/v1/zoom-meetings/{$m->public_id}/summary/share")->assertOk()->assertJsonPath('data.shared', true);
        $this->assertNull($m->fresh()->recording_shared_at, 'sharing the summary does not share the recording');
        $seen = $this->actingAs($student)->getJson("/api/v1/zoom-meetings/{$m->public_id}/summary")->assertOk();
        $this->assertStringContainsString('Edited by the tutor', $seen->json('data.summary_text'));
        $this->assertNull($seen->json('data.generated_at'));
        $this->assertDatabaseHas('notifications', ['user_id' => $student->id, 'type' => 'meeting.summary_shared']);

        // a regenerate must not overwrite the provider's edits silently
        $this->actingAs($provider)->postJson("/api/v1/zoom-meetings/{$m->public_id}/summary/generate", ['regenerate' => true])->assertStatus(422)->assertJsonPath('code', 'SUMMARY_EDITED');

        $this->actingAs($provider)->postJson("/api/v1/zoom-meetings/{$m->public_id}/summary/revoke")->assertOk()->assertJsonPath('data.shared', false);
        $this->assertNull($this->actingAs($student)->getJson("/api/v1/zoom-meetings/{$m->public_id}/summary")->json('data.summary_text'));

        // withdrawing the recording consent also closes a shared summary
        $this->actingAs($provider)->postJson("/api/v1/zoom-meetings/{$m->public_id}/summary/share")->assertOk();
        $m->update(['recording_consent' => 'granted', 'scheduled_at' => now()->addHour(), 'status' => 'scheduled']);
        $this->actingAs($student)->postJson("/api/v1/zoom-meetings/{$m->public_id}/recording/consent", ['decision' => 'withdraw'])->assertOk();
        $this->assertNull($this->actingAs($student)->getJson("/api/v1/zoom-meetings/{$m->public_id}/summary")->json('data.summary_text'));
        $outsider = $this->user('student');
        $this->actingAs($outsider)->getJson("/api/v1/zoom-meetings/{$m->public_id}/summary")->assertForbidden();
    }

    public function test_the_transcript_cleaner_drops_cues_and_timestamps(): void
    {
        $clean = ZoomSummaryService::cleanTranscript("WEBVTT\n\n1\n00:00:01.000 --> 00:00:02.000\nA: hello\n\n2\n00:00:03.000 --> 00:00:04.000\nB: world\n");
        $this->assertSame("A: hello\nB: world", $clean);
    }
}
