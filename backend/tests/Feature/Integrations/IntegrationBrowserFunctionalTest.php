<?php

namespace Tests\Feature\Integrations;

use App\Models\User;
use App\Services\GoogleService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

/** Google Calendar/Drive isolated tests, Google authorization test and the Reverb browser test. Mocked: NOT a live verification. */
class IntegrationBrowserFunctionalTest extends IntegrationTestCase
{
    private function connect(User $user, array $scopes): void
    {
        $user->forceFill([
            'google_id' => 'g-'.$user->id, 'google_refresh_token' => Crypt::encryptString('refresh-token'), 'google_access_token' => Crypt::encryptString('access-token'),
            'google_token_expires_at' => now()->addHour(), 'google_scopes' => $scopes,
        ])->save();
    }

    private function functional(string $key, string $test, array $input = [], string $target = 'active')
    {
        return $this->postJson("/api/v1/admin/integrations/{$key}/functional/{$test}", ['target' => $target, 'input' => $input]);
    }

    public function test_calendar_roundtrip_creates_reads_updates_and_deletes_only_the_test_event(): void
    {
        $marker = null;
        $deleted = [];
        Http::fake(function ($request) use (&$marker, &$deleted) {
            $url = $request->url();
            if ($request->method() === 'POST' && str_contains($url, '/calendars/primary/events')) {
                $marker = $request['description'];

                return Http::response(['id' => 'evt-test-1'], 200);
            }
            if ($request->method() === 'GET' && str_contains($url, '/calendars/primary/events')) {
                return Http::response(['items' => [['id' => 'evt-test-1', 'description' => $marker], ['id' => 'someone-elses-event', 'description' => 'private']]], 200);
            }
            if ($request->method() === 'PATCH') {
                return Http::response(['id' => 'evt-test-1'], 200);
            }
            if ($request->method() === 'DELETE') {
                $deleted[] = $url;

                return Http::response('', 204);
            }

            return Http::response('', 404);
        });
        $admin = $this->admin();
        $this->connect($admin, GoogleService::CALENDAR_SCOPES);
        $this->signIn($admin);

        $res = $this->functional('google_calendar', 'event_roundtrip')->assertOk();
        $this->assertSame('connected', $res->json('data.status'), json_encode($res->json('data.checks')));
        $statuses = collect($res->json('data.checks'))->pluck('status', 'name');
        foreach (['event_create', 'event_read', 'event_update', 'event_delete'] as $step) {
            $this->assertSame('ok', $statuses[$step], $step);
        }
        $this->assertCount(1, $deleted);
        $this->assertStringContainsString('evt-test-1', $deleted[0]);
        $this->assertStringNotContainsString('someone-elses-event', implode(' ', $deleted), 'no other event is ever touched');
    }

    public function test_calendar_and_drive_tests_need_the_administrators_own_authorized_account(): void
    {
        Http::fake();
        $this->signIn($this->admin());
        $this->assertSame('external_setup_required', $this->functional('google_calendar', 'event_roundtrip')->assertOk()->json('data.status'));
        $this->assertSame('external_setup_required', $this->functional('google_drive', 'list_files')->assertOk()->json('data.status'));
        Http::assertNothingSent();
    }

    public function test_drive_lists_files_and_refuses_oversized_test_files_without_importing_anything(): void
    {
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/drive/v3/files/big')) {
                return Http::response(['id' => 'big', 'name' => 'huge.mp3', 'mimeType' => 'audio/mpeg', 'size' => (string) (50 * 1024 * 1024)], 200);
            }

            return Http::response(['files' => [['id' => 'f1', 'name' => 'lecture.mp3', 'mimeType' => 'audio/mpeg']]], 200);
        });
        $admin = $this->admin();
        $this->connect($admin, GoogleService::DRIVE_SCOPES);
        $this->signIn($admin);

        $list = $this->functional('google_drive', 'list_files')->assertOk();
        $this->assertSame('connected', $list->json('data.status'));
        $this->assertStringContainsString('lecture.mp3', $list->json('data.checks.1.message'));

        $big = $this->functional('google_drive', 'read_file', ['file_id' => 'big'])->assertOk();
        $this->assertNotSame('connected', $big->json('data.status'));
        $this->assertSame(0, \App\Models\Lecture::count(), 'a test never creates study records');
    }

    public function test_reverb_event_must_arrive_with_the_exact_nonce_over_a_websocket(): void
    {
        $admin = $this->admin();
        $this->signIn($admin);

        $this->postJson('/api/v1/admin/integrations/reverb/browser/start')->assertOk()->assertJsonPath('published', true)->assertJsonMissingPath('nonce');
        $nonce = Cache::get('integrations:reverb-test:'.$admin->id)['nonce'];
        $this->assertNotEmpty($nonce);

        // a polling fallback never counts
        $bad = $this->postJson('/api/v1/admin/integrations/reverb/browser/report', ['nonce' => $nonce, 'transport' => 'xhr_polling'])->assertOk();
        $this->assertNotSame('connected', $bad->json('data.status'));
        $this->assertFalse($bad->json('data.evidence_recorded'));

        // the nonce is single use: a replay does not work either
        $this->postJson('/api/v1/admin/integrations/reverb/browser/start')->assertOk();
        $this->postJson('/api/v1/admin/integrations/reverb/browser/report', ['nonce' => 'forged-nonce', 'transport' => 'ws'])->assertOk()->assertJsonPath('data.status', 'network_error');

        $this->postJson('/api/v1/admin/integrations/reverb/browser/start')->assertOk();
        $nonce = Cache::get('integrations:reverb-test:'.$admin->id)['nonce'];
        $ok = $this->postJson('/api/v1/admin/integrations/reverb/browser/report', ['nonce' => $nonce, 'transport' => 'ws'])->assertOk();
        $this->assertSame('connected', $ok->json('data.status'));
        $this->assertTrue($ok->json('data.evidence_recorded'));
        $this->assertStringContainsString('authenticated WebSocket', $ok->json('data.checks.0.message'));
        $this->postJson('/api/v1/admin/integrations/reverb/browser/report', ['nonce' => $nonce, 'transport' => 'ws'])->assertOk()->assertJsonPath('data.status', 'network_error');
    }

    public function test_browser_tests_are_for_authorized_admins_only_and_rate_limited(): void
    {
        $this->signIn($this->student());
        $this->postJson('/api/v1/admin/integrations/reverb/browser/start')->assertForbidden();
        $this->signIn($this->admin('plain@example.com'));
        $this->postJson('/api/v1/admin/integrations/reverb/browser/start')->assertForbidden();

        $this->signIn($this->admin());
        foreach (range(1, 10) as $i) {
            $this->postJson('/api/v1/admin/integrations/reverb/browser/start')->assertOk();
        }
        $this->postJson('/api/v1/admin/integrations/reverb/browser/start')->assertStatus(429);
    }

    public function test_google_authorization_test_links_nothing_and_records_the_outcome(): void
    {
        $owner = $this->admin();
        $this->reauth($owner);
        $this->save('google_oauth', ['client_id' => '123-abc.apps.googleusercontent.com', 'client_secret' => 'GOCSPX-secret-0123456789'])->assertCreated();
        $v = \App\Models\IntegrationVersion::where('integration_key', 'google_oauth')->first();
        $this->postJson('/api/v1/admin/integrations/google_oauth/activate', ['version_id' => $v->id, 'approve_untested' => true])->assertOk();

        $url = $this->postJson('/api/v1/admin/integrations/google_oauth/browser/start')->assertOk()->json('authorization_url');
        $this->assertStringContainsString('accounts.google.com', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $state = Cache::get('google:state:'.$q['state']);
        $this->assertSame('diagnostic', $state['intent']);
        $this->assertSame(1, $state['user_id'] ?? $owner->id, 'tied to the administrator running the test');
        $this->assertStringNotContainsString('drive', (string) $q['scope']);
        $this->assertStringNotContainsString('calendar', (string) $q['scope']);

        // the person pressed "Deny": the callback records a failed test and redirects back to the admin page, nothing is linked
        $before = User::count();
        $this->get('/api/v1/auth/google/callback?state='.$q['state'].'&error=access_denied')->assertRedirectContains('/admin/integrations?tab=google_oauth&diag=error');
        $this->assertSame($before, User::count());
        $this->assertNull($owner->fresh()->google_refresh_token);
        $res = $this->getJson('/api/v1/admin/integrations/google_oauth/browser/result')->assertOk();
        $this->assertSame('invalid_credentials', $res->json('data.status'));

        // a successful outcome is judged by the server from what the callback parked
        Cache::put('google:diag:'.$owner->id, ['ok' => true, 'domain' => 'example.org', 'scopes' => ['openid', 'https://www.googleapis.com/auth/userinfo.email', 'https://www.googleapis.com/auth/userinfo.profile']], 600);
        $ok = $this->getJson('/api/v1/admin/integrations/google_oauth/browser/result')->assertOk();
        $this->assertSame('connected', $ok->json('data.status'));
        $this->assertStringContainsString('No account was linked', $ok->json('data.checks.0.message'));
        $this->assertStringNotContainsString('@', json_encode($ok->json('data.checks')), 'the e-mail address itself is never stored');
    }

    private function wav(): string
    {
        $data = str_repeat("  ", 800);

        return 'RIFF'.pack('V', 36 + strlen($data)).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16).'data'.pack('V', strlen($data)).$data;
    }

    public function test_drive_test_import_runs_the_real_checks_on_a_temporary_copy_and_saves_nothing(): void
    {
        $admin = $this->admin();
        $this->connect($admin, GoogleService::DRIVE_SCOPES);
        $this->signIn($admin);
        $before = count(glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.'talimi-drive-*'));

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['www.googleapis.com/drive/v3/files/*alt=media*' => Http::response("Notes\nline two\n", 200), 'www.googleapis.com/drive/v3/files/*' => Http::response(['id' => 't1', 'name' => 'notes.txt', 'mimeType' => 'text/plain', 'size' => '16'], 200)]);
        $ok = $this->functional('google_drive', 'import_file', ['file_id' => 't1'])->assertOk();
        $this->assertSame('connected', $ok->json('data.status'), json_encode($ok->json('data.checks')));
        $this->assertTrue($ok->json('data.evidence_recorded'));
        $this->assertStringContainsString('no lecture, summary or study record was created', collect($ok->json('data.checks'))->firstWhere('name', 'drive_import')['message']);
        $endToEnd = collect($this->getJson('/api/v1/admin/integrations/google_drive')->json('data.health.checks'))->firstWhere('name', 'end_to_end');
        $this->assertSame('ok', $endToEnd['status'] ?? null);
        $this->assertStringContainsString('no lecture, summary or study record was created', (string) ($endToEnd['message'] ?? ''));

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['www.googleapis.com/drive/v3/files/*alt=media*' => Http::response($this->wav(), 200), 'www.googleapis.com/drive/v3/files/*' => Http::response(['id' => 'a1', 'name' => 'lecture.wav', 'mimeType' => 'audio/wav', 'size' => '1644'], 200)]);
        $this->assertSame('connected', $this->functional('google_drive', 'import_file', ['file_id' => 'a1'])->json('data.status'));

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['www.googleapis.com/drive/v3/files/*alt=media*' => Http::response('not a pdf at all', 200), 'www.googleapis.com/drive/v3/files/*' => Http::response(['id' => 'p1', 'name' => 'x.pdf', 'mimeType' => 'application/pdf', 'size' => '16'], 200)]);
        $this->assertNotSame('connected', $this->functional('google_drive', 'import_file', ['file_id' => 'p1'])->json('data.status'));
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['www.googleapis.com/drive/v3/files/*' => Http::response(['id' => 'z1', 'name' => 'x.zip', 'mimeType' => 'application/zip', 'size' => '16'], 200)]);
        $this->assertNotSame('connected', $this->functional('google_drive', 'import_file', ['file_id' => 'z1'])->json('data.status'));

        $this->assertSame(0, \App\Models\Lecture::count());
        $this->assertSame(0, \App\Models\Summary::count());
        $this->assertSame(0, \App\Models\Course::count());
        $this->assertSame($before, count(glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.'talimi-drive-*')), 'temporary copies are deleted');
    }
}
