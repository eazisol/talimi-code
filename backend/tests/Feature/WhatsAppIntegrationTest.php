<?php

namespace Tests\Feature;

use App\Integrations\Security\EndpointGuard;
use App\Jobs\DownloadWhatsAppAttachmentJob;
use App\Jobs\GenerateWhatsAppSummaryJob;
use App\Jobs\ProcessLectureJob;
use App\Jobs\SyncWhatsAppMessagesJob;
use App\Models\Course;
use App\Models\Lecture;
use App\Models\User;
use App\Models\WhatsAppAttachment;
use App\Models\WhatsAppGroup;
use App\Models\WhatsAppGroupMember;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppSummaryRun;
use App\Services\WhatsAppSummaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * WhatsApp module (Green API). Every provider call is mocked (Http::fake): this is NOT live verification.
 * Webhook shapes follow the Green API documentation (typeWebhook / idMessage at the top level, static
 * webhookUrlToken sent as `Authorization: Bearer`).
 */
class WhatsAppIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'wh-token-0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.whatsapp.enabled' => true, 'services.whatsapp.webhook_secret' => self::TOKEN,
            'services.whatsapp.id_instance' => '1101234567', 'services.whatsapp.api_token' => 'instance-token-0123456789',
            'services.gemini.api_key' => 'gem-key-000000000000',
        ]);
        EndpointGuard::$resolver = fn () => ['93.184.216.34'];
        Storage::fake('private');
    }

    protected function tearDown(): void
    {
        EndpointGuard::$resolver = null;
        parent::tearDown();
    }

    private function user(string $role = 'student'): User
    {
        return User::create(['name' => ucfirst($role), 'email' => $role.uniqid().'@example.com', 'password' => 'password', 'role' => $role]);
    }

    private function group(bool $approved = true): WhatsAppGroup
    {
        return WhatsAppGroup::create(['chat_id' => uniqid().'@g.us', 'name' => 'Biology 101', 'admin_approved' => $approved, 'active' => $approved]);
    }

    private function member(WhatsAppGroup $g, User $u, string $status = 'active'): WhatsAppGroupMember
    {
        return WhatsAppGroupMember::create(['whatsapp_group_id' => $g->id, 'user_id' => $u->id, 'status' => $status]);
    }

    private function msg(WhatsAppGroup $g, string $body, string $jid = '972501234567@c.us', ?string $at = null): WhatsAppMessage
    {
        return WhatsAppMessage::create(['whatsapp_group_id' => $g->id, 'green_api_message_id' => uniqid('m'), 'sender_jid' => $jid, 'body' => $body, 'type' => 'textMessage', 'sent_at' => $at ?? now()->subDay()]);
    }

    private function webhook(array $payload, ?string $token = self::TOKEN)
    {
        return $this->postJson('/api/v1/webhooks/whatsapp', $payload, $token === null ? [] : ['Authorization' => 'Bearer '.$token]);
    }

    private function payload(string $chatId, string $id = 'ABC123', array $messageData = null): array
    {
        return [
            'typeWebhook' => 'incomingMessageReceived', 'instanceData' => ['idInstance' => 1101234567], 'timestamp' => 1700000000, 'idMessage' => $id,
            'senderData' => ['chatId' => $chatId, 'sender' => '972501234567@c.us', 'senderName' => 'Dana Levi'],
            'messageData' => $messageData ?? ['typeMessage' => 'textMessage', 'textMessageData' => ['textMessage' => 'Exam moved to Sunday']],
        ];
    }

    // ------------------------------------------------------------------ webhook

    public function test_webhook_needs_the_green_api_bearer_token(): void
    {
        $g = $this->group();
        $this->webhook($this->payload($g->chat_id), null)->assertStatus(401);
        $this->webhook($this->payload($g->chat_id), 'wrong-token')->assertStatus(401);
        $this->postJson('/api/v1/webhooks/whatsapp', $this->payload($g->chat_id), ['X-Talimi-Signature' => 'abc'])->assertStatus(401); // the invented HMAC header is not a thing
        $this->assertSame(0, WhatsAppMessage::count());

        $this->webhook($this->payload($g->chat_id))->assertOk()->assertJsonPath('ok', true);
        $this->assertSame(1, WhatsAppMessage::count());
    }

    public function test_webhook_without_a_configured_token_is_only_open_in_local_and_testing(): void
    {
        config(['services.whatsapp.webhook_secret' => '']);
        $g = $this->group();
        $this->webhook($this->payload($g->chat_id), null)->assertOk(); // testing environment
        config(['app.env' => 'production']);
        $this->webhook($this->payload($g->chat_id, 'XYZ'), null)->assertStatus(401);
    }

    public function test_webhook_parses_the_real_green_api_shape_and_keeps_no_sender_details(): void
    {
        $g = $this->group();
        $this->webhook($this->payload($g->chat_id, 'REAL1'))->assertOk();
        $m = WhatsAppMessage::first();
        $this->assertSame('REAL1', $m->green_api_message_id);
        $this->assertSame('Exam moved to Sunday', $m->body);
        $this->assertSame('972501234567@c.us', $m->sender_jid);
        $this->assertStringNotContainsString('Dana', json_encode($m->raw_payload));
        $this->assertNotNull($g->fresh()->last_message_at);

        // an extended text (link) message
        $this->webhook($this->payload($g->chat_id, 'EXT1', ['typeMessage' => 'extendedTextMessage', 'extendedTextMessageData' => ['text' => 'see https://example.com']]))->assertOk();
        $this->assertSame('see https://example.com', WhatsAppMessage::where('green_api_message_id', 'EXT1')->value('body'));
    }

    public function test_webhook_ignores_other_events_rejects_unknown_groups_and_deduplicates(): void
    {
        $g = $this->group();
        $this->webhook(['typeWebhook' => 'stateInstanceChanged', 'stateInstance' => 'authorized'])->assertOk()->assertJsonPath('ok', true);
        $this->webhook($this->payload('unknown@g.us'))->assertOk()->assertJsonPath('reason', 'group_not_approved');
        $pending = $this->group(false);
        $this->webhook($this->payload($pending->chat_id))->assertOk()->assertJsonPath('reason', 'group_not_approved');
        $this->assertSame(0, WhatsAppMessage::count());

        $this->webhook($this->payload($g->chat_id, 'DUP'))->assertOk();
        $this->webhook($this->payload($g->chat_id, 'DUP'))->assertOk()->assertJsonPath('duplicate', true);
        $this->assertSame(1, WhatsAppMessage::count());
        $this->webhook(['typeWebhook' => 'incomingMessageReceived', 'senderData' => []])->assertStatus(422);
    }

    public function test_webhook_is_off_when_the_integration_is_disabled(): void
    {
        config(['services.whatsapp.enabled' => false]);
        $this->webhook($this->payload($this->group()->chat_id))->assertStatus(503);
    }

    public function test_media_messages_create_an_attachment_and_queue_the_download_without_a_url_in_the_job(): void
    {
        Queue::fake();
        $g = $this->group();
        $this->webhook($this->payload($g->chat_id, 'IMG1', ['typeMessage' => 'imageMessage', 'fileMessageData' => ['downloadUrl' => 'https://media.green-api.com/x/a.jpg', 'caption' => 'slides', 'fileName' => '../../a.jpg', 'mimeType' => 'image/jpeg']]))->assertOk();
        $a = WhatsAppAttachment::first();
        $this->assertSame('a.jpg', $a->filename);
        $this->assertSame('pending', $a->download_status);
        Queue::assertPushed(DownloadWhatsAppAttachmentJob::class, fn ($job) => $job->attachmentId === $a->id && ! property_exists($job, 'url'));
    }

    // ------------------------------------------------------------------ attachment download

    public function test_attachment_download_stores_privately_checks_the_real_type_and_drops_the_url(): void
    {
        $g = $this->group();
        $m = $this->msg($g, 'pic');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $a = WhatsAppAttachment::create(['whatsapp_message_id' => $m->id, 'green_api_url' => 'https://media.green-api.com/x/a.png', 'filename' => 'a.png', 'download_status' => 'pending']);
        Http::swap(new Factory());
        Http::fake(['media.green-api.com/*' => Http::response($png, 200)]);

        DownloadWhatsAppAttachmentJob::dispatchSync($a->id);
        $a->refresh();
        $this->assertSame('downloaded', $a->download_status);
        $this->assertSame('image/png', $a->mime_type);
        $this->assertNull($a->green_api_url, 'the time-limited URL is not kept');
        Storage::disk('private')->assertExists($a->storage_path);
        $this->assertStringStartsWith('whatsapp/'.$g->id.'/', $a->storage_path);

        // an executable disguised as a picture is refused
        $b = WhatsAppAttachment::create(['whatsapp_message_id' => $m->id, 'green_api_url' => 'https://media.green-api.com/x/evil.png', 'filename' => 'evil.png', 'download_status' => 'pending']);
        Http::swap(new Factory());
        Http::fake(['media.green-api.com/*' => Http::response("MZ\x90\x00\x03", 200)]);
        DownloadWhatsAppAttachmentJob::dispatchSync($b->id);
        $this->assertSame('failed', $b->fresh()->download_status);
        $this->assertNull($b->fresh()->storage_path);
    }

    public function test_media_urls_outside_green_api_or_private_addresses_are_never_fetched(): void
    {
        $g = $this->group();
        $m = $this->msg($g, 'pic');
        Http::swap(new Factory());
        Http::fake();
        foreach (['https://evil.example.com/a.png', 'http://169.254.169.254/latest', 'https://media.green-api.com.evil.net/a.png'] as $url) {
            $a = WhatsAppAttachment::create(['whatsapp_message_id' => $m->id, 'green_api_url' => $url, 'download_status' => 'pending']);
            try {
                DownloadWhatsAppAttachmentJob::dispatchSync($a->id);
            } catch (\Throwable) {
            }
            $this->assertSame('failed', $a->fresh()->download_status, $url);
        }
        Http::assertNothingSent();
        EndpointGuard::$resolver = fn () => ['10.0.0.9'];
        $a = WhatsAppAttachment::create(['whatsapp_message_id' => $m->id, 'green_api_url' => 'https://media.green-api.com/a.png', 'download_status' => 'pending']);
        try {
            DownloadWhatsAppAttachmentJob::dispatchSync($a->id);
        } catch (\Throwable) {
        }
        $this->assertSame('failed', $a->fresh()->download_status);
        Http::assertNothingSent();
    }

    // ------------------------------------------------------------------ student access

    public function test_a_student_sees_only_groups_an_admin_granted_them_and_never_raw_messages(): void
    {
        $student = $this->user();
        $other = $this->user();
        $mine = $this->group();
        $theirs = $this->group();
        $this->member($mine, $student);
        $this->member($theirs, $other);
        $this->msg($mine, 'secret exam answers');
        $this->msg($theirs, 'other group content');

        $res = $this->actingAs($student)->getJson('/api/v1/student/whatsapp/groups')->assertOk();
        $this->assertSame([$mine->id], collect($res->json('data'))->pluck('id')->all());
        $this->assertStringNotContainsString('secret exam answers', $res->getContent());
        $this->assertStringNotContainsString('other group content', $res->getContent());
        $this->assertTrue($res->json('enabled'));
    }

    public function test_nothing_is_inferred_from_a_phone_number_or_a_course(): void
    {
        $student = $this->user();
        $student->forceFill(['phone' => '972501234567'])->save();
        $g = $this->group();
        $this->msg($g, 'hello', '972501234567@c.us');
        Course::create(['user_id' => $student->id, 'name' => 'Biology']);

        $this->actingAs($student)->getJson('/api/v1/student/whatsapp/groups')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/v1/student/whatsapp/summaries', ['group_id' => $g->id, 'from' => now()->subDays(2)->toDateString(), 'to' => now()->toDateString()])->assertForbidden();
    }

    public function test_revoked_members_and_unapproved_or_rejected_groups_lose_access_at_once(): void
    {
        $student = $this->user();
        $g = $this->group();
        $m = $this->member($g, $student);
        $this->actingAs($student)->getJson('/api/v1/student/whatsapp/groups')->assertJsonCount(1, 'data');

        $m->update(['status' => 'revoked']);
        $this->getJson('/api/v1/student/whatsapp/groups')->assertJsonCount(0, 'data');
        $m->update(['status' => 'active']);
        $g->update(['admin_approved' => false]);
        $this->getJson('/api/v1/student/whatsapp/groups')->assertJsonCount(0, 'data');
        $g->update(['admin_approved' => true, 'active' => false]);
        $this->getJson('/api/v1/student/whatsapp/groups')->assertJsonCount(0, 'data');
    }

    public function test_when_the_integration_is_off_the_student_sees_an_honest_disabled_state(): void
    {
        config(['services.whatsapp.enabled' => false]);
        $this->actingAs($this->user())->getJson('/api/v1/student/whatsapp/groups')->assertOk()->assertJsonPath('enabled', false)->assertJsonCount(0, 'data');
        $this->postJson('/api/v1/student/whatsapp/summaries', ['group_id' => 1, 'from' => '2026-01-01', 'to' => '2026-01-02'])->assertStatus(503)->assertJsonPath('code', 'WHATSAPP_DISABLED');
    }

    // ------------------------------------------------------------------ summaries

    public function test_requesting_a_summary_validates_dedupes_and_queues_one_job(): void
    {
        Queue::fake();
        $student = $this->user();
        $g = $this->group();
        $this->member($g, $student);
        $this->msg($g, 'First topic', '972501111111@c.us', now()->subDays(2));
        $range = ['group_id' => $g->id, 'from' => now()->subDays(3)->toDateString(), 'to' => now()->toDateString()];

        $this->actingAs($student)->postJson('/api/v1/student/whatsapp/summaries', array_merge($range, ['to' => now()->addDay()->toDateString(), 'from' => now()->subDays(40)->toDateString()]))->assertStatus(422);
        $this->postJson('/api/v1/student/whatsapp/summaries', array_merge($range, ['from' => $range['to'], 'to' => now()->subDay()->toDateString()]))->assertStatus(422);

        $first = $this->postJson('/api/v1/student/whatsapp/summaries', $range)->assertStatus(202)->assertJsonPath('data.status', 'queued');
        $again = $this->postJson('/api/v1/student/whatsapp/summaries', $range)->assertOk();
        $this->assertSame($first->json('data.id'), $again->json('data.id'));
        Queue::assertPushed(GenerateWhatsAppSummaryJob::class, 1);

        // an empty range is reported, not queued
        $empty = array_merge($range, ['from' => now()->subDays(30)->toDateString(), 'to' => now()->subDays(20)->toDateString()]);
        $this->postJson('/api/v1/student/whatsapp/summaries', $empty)->assertStatus(202)->assertJsonPath('data.status', 'no_messages');
        Queue::assertPushed(GenerateWhatsAppSummaryJob::class, 1);
    }

    public function test_the_job_builds_an_anonymised_transcript_and_uses_the_shared_pipeline(): void
    {
        Queue::fake();
        $student = $this->user();
        $g = $this->group();
        $this->member($g, $student);
        $this->msg($g, 'Lab report is due Friday', '972501111111@c.us', now()->subDay());
        $this->msg($g, 'Thanks, noted', '972502222222@c.us', now()->subDay()->addMinute());
        $run = app(WhatsAppSummaryService::class)->request($student, $g, now()->subDays(2), now());

        (new GenerateWhatsAppSummaryJob($run->id))->handle(app(WhatsAppSummaryService::class));

        $run->refresh();
        $this->assertSame('processing', $run->status);
        $lecture = Lecture::findOrFail($run->lecture_id);
        $this->assertSame('manual', $lecture->source_type);
        $this->assertSame($student->id, $lecture->user_id);
        $text = Storage::disk('private')->get($lecture->document_path);
        $this->assertStringContainsString('Member 1: Lab report is due Friday', $text);
        $this->assertStringContainsString('Member 2: Thanks, noted', $text);
        $this->assertStringNotContainsString('972501111111', $text);
        Queue::assertPushed(ProcessLectureJob::class);
        // the job payload is only an id
        Queue::assertPushed(GenerateWhatsAppSummaryJob::class, fn ($j) => $j->runId === $run->id);
    }

    public function test_the_run_follows_its_lecture_to_a_ready_summary_and_a_failed_one(): void
    {
        $student = $this->user();
        $g = $this->group();
        $this->member($g, $student);
        $course = Course::create(['user_id' => $student->id, 'name' => 'WhatsApp groups']);
        $lecture = Lecture::create(['user_id' => $student->id, 'course_id' => $course->id, 'title' => 'x', 'lecture_no' => 1, 'language' => 'auto', 'source_type' => 'manual', 'status' => 'transcribing']);
        $run = WhatsAppSummaryRun::create(['user_id' => $student->id, 'whatsapp_group_id' => $g->id, 'from_date' => now()->subDay(), 'to_date' => now(), 'status' => 'processing', 'lecture_id' => $lecture->id, 'message_count' => 2]);
        $this->actingAs($student)->getJson('/api/v1/student/whatsapp/summaries/'.$run->id)->assertJsonPath('data.status', 'processing');

        $summary = \App\Models\Summary::create(['lecture_id' => $lecture->id, 'title' => 'S', 'content_markdown' => '# ok', 'language' => 'en', 'model' => 'test']);
        $lecture->forceFill(['status' => 'ready'])->save();
        $res = $this->getJson('/api/v1/student/whatsapp/summaries/'.$run->id)->assertOk();
        $this->assertSame('ready', $res->json('data.status'));
        $this->assertSame($summary->id, $res->json('data.summary_id'));
        $this->assertSame('whatsapp', $summary->fresh()->source);

        $lecture2 = Lecture::create(['user_id' => $student->id, 'course_id' => $course->id, 'title' => 'y', 'lecture_no' => 2, 'language' => 'auto', 'source_type' => 'manual', 'status' => 'failed']);
        $run2 = WhatsAppSummaryRun::create(['user_id' => $student->id, 'whatsapp_group_id' => $g->id, 'from_date' => now()->subDay(), 'to_date' => now(), 'status' => 'processing', 'lecture_id' => $lecture2->id]);
        $failed = $this->getJson('/api/v1/student/whatsapp/summaries/'.$run2->id)->json('data');
        $this->assertSame('failed', $failed['status']);
        $this->assertSame('generation_failed', $failed['error_code']);

        Queue::fake();
        $this->postJson('/api/v1/student/whatsapp/summaries/'.$run2->id.'/retry')->assertStatus(202)->assertJsonPath('data.status', 'queued');
        Queue::assertPushed(GenerateWhatsAppSummaryJob::class);
        $this->postJson('/api/v1/student/whatsapp/summaries/'.$run->id.'/retry')->assertStatus(422); // not failed

        // someone else cannot read my run
        $this->actingAs($this->user())->getJson('/api/v1/student/whatsapp/summaries/'.$run->id)->assertNotFound();
    }

    public function test_the_job_fails_cleanly_without_ai_with_revoked_access_or_when_disabled(): void
    {
        Queue::fake();
        $student = $this->user();
        $g = $this->group();
        $m = $this->member($g, $student);
        $this->msg($g, 'hello');
        $service = app(WhatsAppSummaryService::class);

        config(['services.gemini.api_key' => '']);
        $run = $service->request($student, $g, now()->subDays(2), now());
        (new GenerateWhatsAppSummaryJob($run->id))->handle($service);
        $this->assertSame('ai_not_configured', $run->fresh()->error_code);

        config(['services.gemini.api_key' => 'gem-key-000000000000']);
        $run2 = WhatsAppSummaryRun::create(['user_id' => $student->id, 'whatsapp_group_id' => $g->id, 'from_date' => now()->subDays(2), 'to_date' => now(), 'status' => 'queued', 'message_count' => 1]);
        $m->update(['status' => 'revoked']);
        (new GenerateWhatsAppSummaryJob($run2->id))->handle($service);
        $this->assertSame('access_revoked', $run2->fresh()->error_code);
        $this->assertSame(0, Lecture::count());

        config(['services.whatsapp.enabled' => false]);
        $run3 = WhatsAppSummaryRun::create(['user_id' => $student->id, 'whatsapp_group_id' => $g->id, 'from_date' => now()->subDays(2), 'to_date' => now(), 'status' => 'queued']);
        (new GenerateWhatsAppSummaryJob($run3->id))->handle($service);
        $this->assertSame('integration_disabled', $run3->fresh()->error_code);
    }

    // ------------------------------------------------------------------ attachments (student)

    public function test_attachments_are_listed_and_downloaded_only_through_a_short_lived_signed_link_for_members(): void
    {
        $student = $this->user();
        $outsider = $this->user();
        $g = $this->group();
        $this->member($g, $student);
        $m = $this->msg($g, 'file');
        Storage::disk('private')->put('whatsapp/1/x.pdf', '%PDF-1.4 test');
        $a = WhatsAppAttachment::create(['whatsapp_message_id' => $m->id, 'filename' => 'notes.pdf', 'mime_type' => 'application/pdf', 'storage_path' => 'whatsapp/1/x.pdf', 'download_status' => 'downloaded', 'file_size_bytes' => 13]);
        $pending = WhatsAppAttachment::create(['whatsapp_message_id' => $m->id, 'filename' => 'later.pdf', 'download_status' => 'pending']);

        $list = $this->actingAs($student)->getJson('/api/v1/student/whatsapp/groups/'.$g->id.'/attachments')->assertOk();
        $this->assertSame([$a->id], collect($list->json('data'))->pluck('id')->all());
        $this->assertStringNotContainsString('whatsapp/1/x.pdf', $list->getContent(), 'the storage path is never exposed');

        $this->actingAs($outsider)->getJson('/api/v1/student/whatsapp/groups/'.$g->id.'/attachments')->assertForbidden();
        $this->postJson('/api/v1/student/whatsapp/attachments/'.$a->id.'/link')->assertForbidden();
        $this->actingAs($student)->postJson('/api/v1/student/whatsapp/attachments/'.$pending->id.'/link')->assertForbidden();

        $url = $this->actingAs($student)->postJson('/api/v1/student/whatsapp/attachments/'.$a->id.'/link')->assertOk()->json('download_url');
        $this->get($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get(preg_replace('/signature=[^&]+/', 'signature=tampered', $url))->assertForbidden();
        $this->get('/api/v1/student/whatsapp/attachments/'.$a->id.'/file?user='.$student->id)->assertForbidden(); // unsigned

        // access removed after the link was minted: the file route re-checks the membership
        WhatsAppGroupMember::where('user_id', $student->id)->update(['status' => 'revoked']);
        $this->get($url)->assertNotFound();
    }

    // ------------------------------------------------------------------ admin

    public function test_only_admins_reach_the_admin_endpoints(): void
    {
        foreach (['/groups', '/status', '/runs', '/audit'] as $path) {
            $this->app['auth']->forgetGuards();
            $this->getJson('/api/v1/admin/whatsapp'.$path)->assertUnauthorized();
            $this->actingAs($this->user())->getJson('/api/v1/admin/whatsapp'.$path)->assertForbidden();
            $this->actingAs($this->user('mentor'))->getJson('/api/v1/admin/whatsapp'.$path)->assertForbidden();
        }
    }

    public function test_admin_manages_groups_members_course_mapping_and_sees_sync_state_without_message_text(): void
    {
        $admin = $this->user('admin');
        $student = $this->user();
        $g = $this->group(false);
        $this->msg($g, 'private chatter');
        $course = Course::create(['user_id' => $student->id, 'name' => 'Biology']);

        $list = $this->actingAs($admin)->getJson('/api/v1/admin/whatsapp/groups')->assertOk();
        $this->assertStringNotContainsString('private chatter', $list->getContent());
        $this->assertFalse($list->json('data.0.admin_approved'));

        $this->putJson('/api/v1/admin/whatsapp/groups/'.$g->id.'/approve')->assertOk();
        $this->assertTrue($g->fresh()->acceptsMessages());
        $this->postJson('/api/v1/admin/whatsapp/groups/'.$g->id.'/members', ['email' => $admin->email])->assertStatus(422); // only students
        $this->postJson('/api/v1/admin/whatsapp/groups/'.$g->id.'/members', ['email' => $student->email])->assertCreated();
        $this->getJson('/api/v1/admin/whatsapp/groups/'.$g->id.'/members')->assertJsonPath('data.0.email', $student->email);
        $this->getJson('/api/v1/admin/whatsapp/students?q='.substr($student->email, 0, 6))->assertJsonPath('data.0.id', $student->id);
        $this->getJson('/api/v1/admin/whatsapp/students/'.$student->id.'/courses')->assertJsonPath('data.0.id', $course->id);
        $this->postJson('/api/v1/admin/whatsapp/approvals', ['whatsapp_group_id' => $g->id, 'course_id' => $course->id])->assertCreated();
        $this->getJson('/api/v1/admin/whatsapp/groups')->assertJsonPath('data.0.courses.0.course', 'Biology')->assertJsonPath('data.0.members_count', 1);

        $memberId = WhatsAppGroupMember::first()->id;
        $this->deleteJson('/api/v1/admin/whatsapp/members/'.$memberId)->assertOk();
        $this->actingAs($student)->getJson('/api/v1/student/whatsapp/groups')->assertJsonCount(0, 'data');

        $this->actingAs($admin)->putJson('/api/v1/admin/whatsapp/groups/'.$g->id.'/reject')->assertOk();
        $this->assertFalse($g->fresh()->acceptsMessages());
        $this->postJson('/api/v1/admin/whatsapp/approvals', ['whatsapp_group_id' => $g->id, 'course_id' => $course->id])->assertStatus(422);
        $this->getJson('/api/v1/admin/whatsapp/audit')->assertOk();
    }

    public function test_group_sync_never_approves_and_never_leaks_the_instance_token(): void
    {
        $admin = $this->user('admin');
        Http::swap(new Factory());
        Http::fake(['api.green-api.com/*' => Http::response([['id' => '120363@g.us', 'name' => 'Algorithms'], ['id' => '97250@c.us', 'name' => 'A person']], 200)]);
        $this->actingAs($admin)->postJson('/api/v1/admin/whatsapp/groups/sync')->assertOk()->assertJsonPath('synced', 1);
        $this->assertFalse(WhatsAppGroup::first()->admin_approved);

        Http::swap(new Factory());
        Http::fake(['api.green-api.com/*' => Http::response('boom', 500)]);
        $res = $this->postJson('/api/v1/admin/whatsapp/groups/sync')->assertStatus(502);
        $this->assertStringNotContainsString('instance-token-0123456789', $res->getContent());

        config(['services.whatsapp.api_token' => '']);
        $this->assertFalse((new \App\Services\GreenApiClient())->hasCredentials()); // the controller then answers 503 WHATSAPP_NOT_CONFIGURED
    }

    public function test_admin_status_explains_the_real_webhook_authentication_and_links_the_integration_tab(): void
    {
        $res = $this->actingAs($this->user('admin'))->getJson('/api/v1/admin/whatsapp/status')->assertOk();
        $this->assertTrue($res->json('data.enabled'));
        $this->assertTrue($res->json('data.webhook_token_configured'));
        $this->assertStringContainsString('Bearer', $res->json('data.webhook_auth'));
        $this->assertStringEndsWith('/api/v1/webhooks/whatsapp', $res->json('data.webhook_url'));
        $this->assertSame('/admin/integrations?tab=whatsapp_green_api', $res->json('data.integration_tab'));
        $this->assertStringNotContainsString(self::TOKEN, $res->getContent());
    }

    public function test_admin_can_retry_failed_attachments_and_runs_and_see_sanitized_errors(): void
    {
        Queue::fake();
        $admin = $this->user('admin');
        $g = $this->group();
        $m = $this->msg($g, 'f');
        $a = WhatsAppAttachment::create(['whatsapp_message_id' => $m->id, 'green_api_url' => 'https://media.green-api.com/a.pdf', 'download_status' => 'failed', 'download_error' => 'Download failed']);
        $this->actingAs($admin)->getJson('/api/v1/admin/whatsapp/groups/'.$g->id.'/attachments')->assertJsonPath('data.0.status', 'failed');
        $this->postJson('/api/v1/admin/whatsapp/attachments/'.$a->id.'/retry')->assertStatus(202);
        Queue::assertPushed(DownloadWhatsAppAttachmentJob::class);

        $student = $this->user();
        $run = WhatsAppSummaryRun::create(['user_id' => $student->id, 'whatsapp_group_id' => $g->id, 'from_date' => now()->subDay(), 'to_date' => now(), 'status' => 'failed', 'error_code' => 'ai_not_configured', 'error_message' => 'The AI provider is not configured.']);
        $this->getJson('/api/v1/admin/whatsapp/runs?status=failed')->assertJsonPath('data.0.error_code', 'ai_not_configured');
        $this->postJson('/api/v1/admin/whatsapp/runs/'.$run->id.'/retry')->assertStatus(202);
        Queue::assertPushed(GenerateWhatsAppSummaryJob::class);
        $this->postJson('/api/v1/admin/whatsapp/runs/'.$run->id.'/retry')->assertStatus(422);
    }

    public function test_history_sync_job_maps_green_api_history_and_records_sync_state(): void
    {
        Queue::fake([DownloadWhatsAppAttachmentJob::class]);
        $g = $this->group();
        Http::swap(new Factory());
        Http::fake(['api.green-api.com/*' => Http::response([
            ['idMessage' => 'H1', 'timestamp' => 1700000000, 'typeMessage' => 'textMessage', 'senderId' => '972501@c.us', 'textMessage' => 'hi'],
            ['idMessage' => 'H2', 'timestamp' => 1700000100, 'typeMessage' => 'documentMessage', 'senderId' => '972501@c.us', 'downloadUrl' => 'https://media.green-api.com/f.pdf', 'fileName' => 'f.pdf', 'mimeType' => 'application/pdf'],
        ], 200)]);

        SyncWhatsAppMessagesJob::dispatchSync($g->id);
        SyncWhatsAppMessagesJob::dispatchSync($g->id); // idempotent

        $this->assertSame(2, WhatsAppMessage::count());
        $this->assertSame(1, WhatsAppAttachment::count());
        $this->assertNotNull($g->fresh()->last_sync_at);
        $this->assertNull($g->fresh()->last_sync_error);
        Queue::assertPushed(DownloadWhatsAppAttachmentJob::class, 1);
    }

    public function test_the_admin_whatsapp_endpoints_belong_to_admins_only(): void
    {
        $g = $this->group();
        $paths = [
            ['get', '/api/v1/admin/whatsapp/status'],
            ['get', '/api/v1/admin/whatsapp/groups'],
            ['put', '/api/v1/admin/whatsapp/groups/'.$g->id.'/approve'],
            ['get', '/api/v1/admin/whatsapp/groups/'.$g->id.'/members'],
            ['get', '/api/v1/admin/whatsapp/runs'],
            ['get', '/api/v1/admin/whatsapp/audit'],
        ];
        foreach ($paths as [$method, $path]) {
            $this->app['auth']->forgetGuards();
            $this->{$method.'Json'}($path)->assertUnauthorized();
            foreach (['student', 'mentor'] as $role) {
                $this->actingAs($this->user($role))->{$method.'Json'}($path)->assertForbidden();
            }
        }
        $this->actingAs($this->user('admin'))->getJson('/api/v1/admin/whatsapp/status')->assertOk();
        // and the student endpoints reject mentors and admins
        $this->actingAs($this->user('mentor'))->getJson('/api/v1/student/whatsapp/groups')->assertForbidden();
    }
}
