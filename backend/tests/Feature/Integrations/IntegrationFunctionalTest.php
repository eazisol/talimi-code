<?php

namespace Tests\Feature\Integrations;

use App\Models\IntegrationAuditLog;
use App\Models\IntegrationHealth;
use App\Models\IntegrationTestResult;
use App\Models\IntegrationVersion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

/** Admin functional testing center. Every provider call is mocked (Http::fake): this is NOT a live verification. */
class IntegrationFunctionalTest extends IntegrationTestCase
{
    private function functional(string $key, string $test, array $input = [], string $target = 'pending')
    {
        return $this->postJson("/api/v1/admin/integrations/{$key}/functional/{$test}", ['target' => $target, 'input' => $input]);
    }

    private function configureWebxceed(): void
    {
        $this->reauth($this->admin());
        $this->save('webxceed', ['api_key' => 'crm-key-0123456789abcdef', 'from' => 'Talimi'])->assertCreated();
    }

    public function test_every_integration_lists_its_functional_tests_with_inputs(): void
    {
        $this->signIn($this->admin());
        $expected = [
            'smtp' => ['send_email', 'confirm_inbox'], 'webxceed' => ['send_email', 'confirm_inbox'], 'gemini' => ['prompt'], 'openai' => ['prompt'],
            'ai_settings' => ['models'], 'aws_storage' => ['object_roundtrip'], 'whatsapp_green_api' => ['webhook_receipt', 'group_sync', 'phone_match', 'summary_readiness', 'summary_generation'],
            'payments' => ['sandbox_readiness'],
        ];
        foreach ($expected as $key => $ids) {
            $got = collect($this->getJson("/api/v1/admin/integrations/{$key}")->assertOk()->json('data.functional'))->pluck('id')->all();
            $this->assertSame($ids, $got, $key);
        }
        $mail = collect($this->getJson('/api/v1/admin/integrations/smtp')->json('data.functional'))->firstWhere('id', 'send_email');
        $this->assertSame('recipient', $mail['inputs'][0]['name']);
        $this->assertSame('{admin_email}', $mail['inputs'][0]['default']);
    }

    public function test_only_authorized_admins_can_run_functional_tests(): void
    {
        $this->signIn($this->student());
        $this->functional('webxceed', 'send_email', ['recipient' => 'a@example.com'])->assertForbidden();
        $this->signIn($this->admin('plain@example.com'));
        $this->functional('webxceed', 'send_email', ['recipient' => 'a@example.com'])->assertForbidden();
    }

    public function test_webxceed_sends_a_real_email_to_an_editable_recipient_and_is_not_operational_until_inbox_is_confirmed(): void
    {
        Http::fake(['*' => Http::response(['ok' => true], 200)]);
        $owner = $this->admin();
        $this->reauth($owner);
        $this->save('webxceed', ['api_key' => 'crm-key-0123456789abcdef', 'from' => 'Talimi'])->assertCreated();
        $v = IntegrationVersion::where('integration_key', 'webxceed')->first();
        $this->postJson('/api/v1/admin/integrations/webxceed/activate', ['version_id' => $v->id, 'approve_untested' => true])->assertOk();
        $this->postJson('/api/v1/admin/integrations/webxceed/enable')->assertOk();
        $this->postJson('/api/v1/admin/integrations/webxceed/test', ['target' => 'active'])->assertOk();

        $res = $this->functional('webxceed', 'send_email', ['recipient' => 'someone@example.org', 'subject' => 'Hello', 'message' => 'Body text'], 'active')->assertOk();
        $names = collect($res->json('data.checks'))->keyBy('name');
        $this->assertSame('ok', $names['provider_accepted']['status']);
        $this->assertSame('warning', $names['inbox_delivery']['status'], 'acceptance is not inbox delivery');
        $this->assertFalse($res->json('data.evidence_recorded'));
        $this->assertNotSame('operational', $res->json('status_detail.state'));
        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_contains($r->url(), 'send-email') && $r['recipients'] === 'someone@example.org' && $r['subject'] === 'Hello');

        // a person confirms the inbox: now (and only now) the integration can be operational
        $ok = $this->functional('webxceed', 'confirm_inbox', ['address' => 'someone@example.org'], 'active')->assertOk();
        $this->assertTrue($ok->json('data.evidence_recorded'));
        $this->assertSame('operational', $ok->json('status_detail.state'));
        $this->assertTrue(IntegrationAuditLog::where('action', 'functional_test')->count() >= 2);
        foreach (IntegrationTestResult::all() as $row) {
            $this->assertStringNotContainsString('Body text', json_encode($row->getAttributes()), 'the message body is never stored');
            $this->assertStringNotContainsString('crm-key-0123456789abcdef', json_encode($row->getAttributes()));
        }
    }

    public function test_confirming_the_inbox_needs_a_test_email_first(): void
    {
        $this->configureWebxceed();
        $res = $this->functional('webxceed', 'confirm_inbox', ['address' => 'a@example.org'], 'active')->assertOk();
        $this->assertFalse($res->json('data.evidence_recorded'));
        $this->assertNotSame('connected', $res->json('data.status'));
    }

    public function test_a_pending_test_never_changes_the_live_health_or_activates_anything(): void
    {
        Http::fake(['*' => Http::response(['ok' => true], 200)]);
        $this->configureWebxceed();
        $before = IntegrationHealth::where('integration_key', 'webxceed')->count();
        $this->functional('webxceed', 'send_email', ['recipient' => 'a@example.org'])->assertOk();
        $this->assertSame($before, IntegrationHealth::where('integration_key', 'webxceed')->count());
        $this->assertNull(\App\Models\IntegrationConfig::where('integration_key', 'webxceed')->first()->active_version_id);
    }

    public function test_input_is_validated_and_abuse_is_rate_limited(): void
    {
        Http::fake(['*' => Http::response(['ok' => true], 200)]);
        $this->configureWebxceed();
        $this->functional('webxceed', 'send_email', ['recipient' => 'not-an-email'])->assertStatus(422);
        $this->functional('webxceed', 'send_email', ['recipient' => 'a@example.org', 'subject' => "x\r\nBcc: evil@example.org"])->assertStatus(422);
        $this->functional('webxceed', 'send_email', ['recipient' => 'a@example.org', 'host' => 'evil.example'])->assertStatus(422);
        $this->functional('webxceed', 'send_email', ['recipient' => 'a@example.org', 'message' => str_repeat('x', 1001)])->assertStatus(422);
        $this->functional('webxceed', 'no_such_test')->assertStatus(404);
        $this->functional('webxceed', 'send_email', ['recipient' => 'a@example.org'], 'sideways')->assertStatus(422);

        // the same recipient can only be mailed three times an hour
        RateLimiter::clear('x');
        foreach (range(1, 3) as $i) {
            $this->functional('webxceed', 'send_email', ['recipient' => 'limit@example.org'])->assertOk();
        }
        $this->functional('webxceed', 'send_email', ['recipient' => 'limit@example.org'])->assertStatus(429);
        // and an administrator at most five times in ten minutes
        foreach (range(1, 2) as $i) {
            $this->functional('webxceed', 'send_email', ['recipient' => "other{$i}@example.org"])->assertOk();
        }
        $this->functional('webxceed', 'send_email', ['recipient' => 'other9@example.org'])->assertStatus(429);
    }

    public function test_smtp_refuses_an_unapproved_host_and_never_connects(): void
    {
        $this->reauth($this->admin());
        $this->save('smtp', ['mailer' => 'log', 'from_address' => 'noreply@example.org'])->assertCreated();
        $res = $this->functional('smtp', 'send_email', ['recipient' => 'a@example.org'])->assertOk();
        $this->assertSame('unsupported', $res->json('data.status'));
    }

    public function test_gemini_prompt_returns_the_real_answer_duration_and_usage(): void
    {
        Http::fake(['*generativelanguage*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => 'I am working.']]]]], 'usageMetadata' => ['totalTokenCount' => 12]], 200)]);
        $this->reauth($this->admin());
        $this->save('gemini', ['api_key' => 'AIzaSyTESTKEY0123456789', 'summary_model' => 'gemini-test-1', 'summary_fallback_models' => 'gemini-test-2'])->assertCreated();
        $options = collect($this->getJson('/api/v1/admin/integrations/gemini')->json('data.functional.0.inputs'))->firstWhere('name', 'model');
        $this->assertNotNull($options);

        $res = $this->functional('gemini', 'prompt', ['model' => 'gemini-test-1', 'prompt' => 'Say hi'])->assertOk();
        $check = collect($res->json('data.checks'))->firstWhere('name', 'model_response');
        $this->assertSame('ok', $check['status']);
        $this->assertStringContainsString('I am working.', $check['message']);
        $this->assertStringContainsString('12 tokens', $check['message']);
        $this->assertStringNotContainsString('AIzaSyTESTKEY0123456789', $res->getContent());
        // a model that is not configured cannot be chosen
        $this->functional('gemini', 'prompt', ['model' => 'gpt-evil', 'prompt' => 'Say hi'])->assertStatus(422);
    }

    public function test_openai_prompt_reports_quota_errors_without_leaking_the_key(): void
    {
        Http::fake(['*openai*' => Http::response(['error' => ['message' => 'You exceeded your current quota sk-leak-1234567890']], 429)]);
        $this->reauth($this->admin());
        $this->save('openai', ['api_key' => 'sk-test-0123456789abcdef', 'summary_model' => 'gpt-test'])->assertCreated();
        $res = $this->functional('openai', 'prompt', ['model' => 'gpt-test', 'prompt' => 'Say hi'])->assertOk();
        $this->assertNotSame('connected', $res->json('data.status'));
        $this->assertStringNotContainsString('sk-test-0123456789abcdef', $res->getContent());
    }

    public function test_ai_settings_tests_the_primary_model_and_each_fallback(): void
    {
        Http::fake(function ($request) {
            return str_contains($request->url(), 'gemini-down')
                ? Http::response(['error' => ['message' => 'unavailable']], 503)
                : Http::response(['candidates' => [['content' => ['parts' => [['text' => 'ok '.basename(parse_url($request->url(), PHP_URL_PATH))]]]]], 'usageMetadata' => ['totalTokenCount' => 5]], 200);
        });
        $owner = $this->admin();
        $this->reauth($owner);
        $this->save('gemini', ['api_key' => 'AIzaSyTESTKEY0123456789', 'summary_model' => 'gemini-primary', 'summary_fallback_models' => 'gemini-down'])->assertCreated();
        $v = IntegrationVersion::where('integration_key', 'gemini')->first();
        $this->postJson('/api/v1/admin/integrations/gemini/activate', ['version_id' => $v->id, 'approve_untested' => true])->assertOk();
        $this->save('ai_settings', ['active_provider' => 'gemini'])->assertCreated();

        $res = $this->functional('ai_settings', 'models', ['prompt' => 'Say hi'])->assertOk();
        $messages = collect($res->json('data.checks'))->where('name', 'model_response')->pluck('message')->implode(' | ');
        $this->assertStringContainsString('Primary model', $messages);
        $this->assertSame('failed', collect($res->json('data.checks'))->where('status', 'failed')->first()['status'] ?? 'none');
        $this->assertNotSame('connected', $res->json('data.status'), 'a failing fallback is reported, not hidden');
    }

    public function test_s3_round_trip_writes_reads_and_deletes_only_the_test_object(): void
    {
        $stored = null;
        Http::fake(function ($request) use (&$stored) {
            if ($request->method() === 'PUT') {
                $stored = $request->body();

                return Http::response('', 200);
            }
            if ($request->method() === 'GET') {
                return Http::response((string) $stored, 200);
            }

            return Http::response('', 204);
        });
        $this->reauth($this->admin());
        $this->save('aws_storage', ['access_key_id' => 'AKIATESTKEY000000000', 'secret_access_key' => 'secret/Key+0123456789abcdefghijklmnop', 'region' => 'eu-central-1', 'bucket' => 'talimi-test-bucket'])->assertCreated();

        $res = $this->functional('aws_storage', 'object_roundtrip')->assertOk();
        $this->assertSame('connected', $res->json('data.status'));
        $names = collect($res->json('data.checks'))->pluck('status', 'name');
        $this->assertSame('ok', $names['object_write']);
        $this->assertSame('ok', $names['object_read']);
        $this->assertSame('ok', $names['object_delete']);
        $methods = collect(Http::recorded())->map(fn ($p) => $p[0]->method())->all();
        $this->assertSame(['PUT', 'GET', 'DELETE'], $methods);
        foreach (Http::recorded() as [$request]) {
            $this->assertStringContainsString('/integration-tests/', $request->url(), 'only the isolated prefix is ever touched');
        }
        $this->assertStringNotContainsString('secret/Key', $res->getContent());
    }

    public function test_s3_reports_a_failed_cleanup(): void
    {
        $stored = null;
        Http::fake(function ($request) use (&$stored) {
            if ($request->method() === 'PUT') {
                $stored = $request->body();

                return Http::response('', 200);
            }

            return $request->method() === 'GET' ? Http::response((string) $stored, 200) : Http::response('denied', 403);
        });
        $this->reauth($this->admin());
        $this->save('aws_storage', ['access_key_id' => 'AKIATESTKEY000000000', 'secret_access_key' => 'secret/Key+0123456789abcdefghijklmnop', 'region' => 'eu-central-1', 'bucket' => 'talimi-test-bucket'])->assertCreated();
        $res = $this->functional('aws_storage', 'object_roundtrip')->assertOk();
        $this->assertNotSame('connected', $res->json('data.status'));
        $this->assertStringContainsString('Cleanup failed', collect($res->json('data.checks'))->firstWhere('name', 'object_delete')['message']);
    }

    public function test_whatsapp_webhook_group_phone_and_summary_readiness_checks(): void
    {
        $this->reauth($this->admin());
        $this->save('whatsapp_green_api', ['id_instance' => '1101000001', 'api_token' => 'abc123abc123abc123abc123', 'webhook_secret' => str_repeat('a', 40)])->assertCreated();

        $this->assertSame('external_setup_required', $this->functional('whatsapp_green_api', 'webhook_receipt')->json('data.status'));
        $this->assertSame('external_setup_required', $this->functional('whatsapp_green_api', 'group_sync')->json('data.status'));

        $groupId = DB::table('whatsapp_groups')->insertGetId(['chat_id' => '123@g.us', 'name' => 'Test group', 'member_count' => 2, 'admin_approved' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $student = \App\Models\User::create(['name' => 'Verified', 'email' => 'v@example.com', 'password' => 'password', 'role' => 'student']);
        $student->forceFill(['phone' => '+972501234567'])->save();
        DB::table('users')->where('id', $student->id)->update(['phone_verified_at' => now()]);
        DB::table('whatsapp_group_participants')->insert(['whatsapp_group_id' => $groupId, 'jid' => '972501234567@c.us', 'phone' => '972501234567', 'is_admin' => false, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('whatsapp_messages')->insert(['whatsapp_group_id' => $groupId, 'green_api_message_id' => 'M1', 'type' => 'text', 'sent_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame('connected', $this->functional('whatsapp_green_api', 'webhook_receipt')->json('data.status'));
        $this->assertSame('ok', collect($this->functional('whatsapp_green_api', 'group_sync')->json('data.checks'))->firstWhere('name', 'phone_matching')['status']);
        $match = $this->functional('whatsapp_green_api', 'phone_match', ['phone' => '+972 50 123 4567'])->assertOk();
        $this->assertSame('connected', $match->json('data.status'));
        $this->assertStringNotContainsString('Verified', $match->getContent(), 'no personal data is returned');
        $this->assertSame('external_setup_required', $this->functional('whatsapp_green_api', 'phone_match', ['phone' => '+972 54 000 0000'])->json('data.status'));
        $this->functional('whatsapp_green_api', 'phone_match', ['phone' => '12'])->assertOk()->assertJsonPath('data.status', 'not_configured');
        $sum = $this->functional('whatsapp_green_api', 'summary_readiness', ['group' => (string) $groupId, 'days' => 7])->assertOk();
        $this->assertSame('connected', $sum->json('data.status'));
        $this->functional('whatsapp_green_api', 'summary_readiness', ['group' => '99999'])->assertStatus(422);
    }

    public function test_payments_sandbox_framework_never_contacts_a_provider(): void
    {
        Http::fake();
        $this->signIn($this->admin());
        $res = $this->functional('payments', 'sandbox_readiness', [], 'active')->assertOk();
        $this->assertSame('unsupported', $res->json('data.status'));
        Http::assertNothingSent();
    }

    public function test_whatsapp_ai_summary_test_uses_an_approved_group_and_saves_nothing(): void
    {
        config(['services.gemini.api_key' => 'AIzaSyTESTKEY0123456789', 'services.summary_model' => 'gemini']);
        Http::fake(['*generativelanguage*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => "- The exam is on Monday\n- Bring the notes\n- Room changed to B12"]]]]], 'usageMetadata' => ['totalTokenCount' => 30]], 200)]);
        $this->reauth($this->admin());
        $this->save('whatsapp_green_api', ['id_instance' => '1101000001', 'api_token' => 'abc123abc123abc123abc123', 'webhook_secret' => str_repeat('a', 40)])->assertCreated();
        $v = IntegrationVersion::where('integration_key', 'whatsapp_green_api')->first();
        $this->postJson('/api/v1/admin/integrations/whatsapp_green_api/activate', ['version_id' => $v->id, 'approve_untested' => true])->assertOk();
        $this->postJson('/api/v1/admin/integrations/whatsapp_green_api/enable')->assertOk();
        $groupId = DB::table('whatsapp_groups')->insertGetId(['chat_id' => '123@g.us', 'name' => 'Test group', 'member_count' => 2, 'admin_approved' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $other = DB::table('whatsapp_groups')->insertGetId(['chat_id' => '999@g.us', 'name' => 'Unapproved', 'member_count' => 2, 'admin_approved' => false, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);

        // pending target is refused: end-to-end proof runs only on the ACTIVE configuration
        $this->functional('whatsapp_green_api', 'summary_generation', ['group' => (string) $groupId], 'pending')->assertStatus(422);
        $this->assertSame('external_setup_required', $this->functional('whatsapp_green_api', 'summary_generation', ['group' => (string) $groupId], 'active')->json('data.status'));

        DB::table('whatsapp_messages')->insert([
            ['whatsapp_group_id' => $groupId, 'green_api_message_id' => 'A1', 'type' => 'text', 'body' => 'Exam is on Monday', 'sender_jid' => '972501111111@c.us', 'sent_at' => now()->subHour(), 'created_at' => now(), 'updated_at' => now()],
            ['whatsapp_group_id' => $groupId, 'green_api_message_id' => 'A2', 'type' => 'text', 'body' => 'Room is B12 now', 'sender_jid' => '972502222222@c.us', 'sent_at' => now()->subMinutes(30), 'created_at' => now(), 'updated_at' => now()],
        ]);
        $res = $this->functional('whatsapp_green_api', 'summary_generation', ['group' => (string) $groupId], 'active')->assertOk();
        $this->assertSame('connected', $res->json('data.status'), json_encode($res->json('data.checks')));
        $this->assertTrue($res->json('data.evidence_recorded'), 'summary_generation is the WhatsApp end-to-end proof; readiness alone is not');
        $messages = collect($res->json('data.checks'))->pluck('message')->implode(' | ');
        $this->assertStringContainsString('2 message(s)', $messages);
        $endToEnd = collect($this->getJson('/api/v1/admin/integrations/whatsapp_green_api')->json('data.health.checks'))->firstWhere('name', 'end_to_end');
        $this->assertSame('ok', $endToEnd['status'] ?? null);
        $this->assertStringContainsString('Nothing was saved', (string) ($endToEnd['message'] ?? ''));
        $this->assertStringContainsString('Nothing was saved', $messages);
        $this->assertStringNotContainsString('972501111111', $res->getContent());
        $this->assertStringNotContainsString('Exam is on Monday', json_encode(IntegrationTestResult::all()->toArray()), 'message text is never stored in the history');
        Http::assertSent(fn ($r) => str_contains($r->url(), 'generativelanguage') && str_contains(json_encode($r->data()), 'Member 1') && ! str_contains(json_encode($r->data()), '972501111111'));
        $this->assertSame(0, \App\Models\Lecture::count());
        $this->assertSame(0, DB::table('whatsapp_summary_runs')->count());

        $this->functional('whatsapp_green_api', 'summary_generation', ['group' => (string) $other], 'active')->assertStatus(422); // not even offered as an option
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*generativelanguage*' => Http::response(['error' => ['message' => 'down']], 503)]);
        $this->assertNotSame('connected', $this->functional('whatsapp_green_api', 'summary_generation', ['group' => (string) $groupId], 'active')->json('data.status'));
    }
}
