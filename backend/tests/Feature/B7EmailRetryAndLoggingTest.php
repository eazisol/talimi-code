<?php

namespace Tests\Feature;

use App\Exceptions\EmailDeliveryException;
use App\Jobs\SendNotificationEmailJob;
use App\Models\AppNotification;
use App\Models\User;
use App\Services\EmailService;
use Illuminate\Contracts\Queue\Job as QueueJobContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * B7 item 4: only the queued job rethrows CRM failures (so the queue can retry); every other
 * caller stays non-throwing, and logs carry a status and a masked address, never a body or a
 * recipient list. Http::fake only.
 */
class B7EmailRetryAndLoggingTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::create([
            'name' => 'Reem', 'email' => 'reem.secret@example.com', 'password' => 'password', 'role' => 'student',
        ]);
    }

    private function notification(User $user): AppNotification
    {
        return AppNotification::create([
            'user_id' => $user->id, 'type' => 'forum.replied', 'title' => 'New reply', 'body' => 'Hello',
        ]);
    }

    private function jobFor(AppNotification $notification, ?object $queueJob = null): SendNotificationEmailJob
    {
        $job = new SendNotificationEmailJob($notification);

        if ($queueJob) {
            $job->setJob($queueJob);
        }

        return $job;
    }

    private function workerJob(): QueueJobContract
    {
        return Mockery::mock(QueueJobContract::class);
    }

    // ---- default (synchronous) path never throws ---------------------------------------

    #[DataProvider('failures')]
    public function test_send_email_never_throws_by_default(callable $fake): void
    {
        Http::fake(['*' => $fake]);

        $sent = app(EmailService::class)->sendEmail('<p>Hi</p>', 'a@example.com', 'Subject');

        $this->assertFalse($sent);
    }

    /** @return array<string, array{callable}> */
    public static function failures(): array
    {
        return [
            '500' => [fn () => Http::response('boom', 500)],
            '429' => [fn () => Http::response('slow down', 429)],
            '422' => [fn () => Http::response('bad', 422)],
            'connection' => [fn () => throw new ConnectionException('timed out')],
        ];
    }

    public function test_send_email_reports_true_on_success(): void
    {
        Http::fake(['*' => Http::response(['ok' => true])]);

        $this->assertTrue(app(EmailService::class)->sendEmail('<p>Hi</p>', 'a@example.com', 'Subject'));
    }

    public function test_the_throwing_variant_raises_a_retryable_exception_for_5xx_and_429(): void
    {
        $statuses = [500, 502, 503, 429, 408];
        // Stubs registered by Http::fake accumulate (first match wins), so queue them in order.
        $sequence = Http::sequence();
        foreach ($statuses as $status) {
            $sequence->push('x', $status);
        }
        Http::fake(['*' => $sequence]);

        foreach ($statuses as $status) {
            try {
                app(EmailService::class)->sendEmail('<p>Hi</p>', 'a@example.com', 'Subject', throwOnFailure: true);
                $this->fail("Expected a throw for {$status}");
            } catch (EmailDeliveryException $e) {
                $this->assertSame($status, $e->status);
                $this->assertTrue($e->retryable, "HTTP {$status} should be retryable");
                $this->assertSame("Email API responded with HTTP {$status}", $e->getMessage());
            }
        }
    }

    public function test_the_throwing_variant_marks_other_4xx_as_not_retryable(): void
    {
        Http::fake(['*' => Http::response('bad', 422)]);

        try {
            app(EmailService::class)->sendEmail('<p>Hi</p>', 'a@example.com', 'Subject', throwOnFailure: true);
            $this->fail('Expected a throw.');
        } catch (EmailDeliveryException $e) {
            $this->assertFalse($e->retryable);
        }
    }

    public function test_the_throwing_variant_wraps_connection_errors_as_retryable(): void
    {
        Http::fake(['*' => fn () => throw new ConnectionException('cURL error 28: timed out')]);

        try {
            app(EmailService::class)->sendEmail('<p>Hi</p>', 'a@example.com', 'Subject', throwOnFailure: true);
            $this->fail('Expected a throw.');
        } catch (EmailDeliveryException $e) {
            $this->assertTrue($e->retryable);
            $this->assertNull($e->status);
            $this->assertInstanceOf(ConnectionException::class, $e->getPrevious());
        }
    }

    public function test_skips_never_throw_even_in_the_throwing_variant(): void
    {
        Http::fake();
        $email = app(EmailService::class);

        config(['services.talimi_email.enabled' => false]);
        $this->assertFalse($email->sendEmail('<p>Hi</p>', 'a@example.com', 'S', throwOnFailure: true));

        config(['services.talimi_email.enabled' => true, 'services.talimi_email.api_key' => '']);
        $this->assertFalse($email->sendEmail('<p>Hi</p>', 'a@example.com', 'S', throwOnFailure: true));

        config(['services.talimi_email.api_key' => 'k']);
        $this->assertFalse($email->sendEmail('<p>Hi</p>', 'not-an-email', 'S', throwOnFailure: true));

        Http::assertNothingSent();
    }

    // ---- the job: retries only on a real worker ----------------------------------------

    public function test_the_job_rethrows_on_a_worker_so_the_queue_retries(): void
    {
        Http::fake(['*' => Http::response('boom', 500)]);
        $job = $this->jobFor($this->notification($this->user()), $this->workerJob());

        $this->expectException(EmailDeliveryException::class);

        $job->handle(app(EmailService::class));
    }

    public function test_the_job_rethrows_connection_failures_on_a_worker(): void
    {
        Http::fake(['*' => fn () => throw new ConnectionException('timed out')]);
        $job = $this->jobFor($this->notification($this->user()), $this->workerJob());

        $this->expectException(EmailDeliveryException::class);

        $job->handle(app(EmailService::class));
    }

    public function test_the_job_fails_immediately_on_a_non_retryable_4xx_instead_of_retrying(): void
    {
        Http::fake(['*' => Http::response('bad request', 422)]);
        $queueJob = $this->workerJob();
        $queueJob->shouldReceive('fail')->once()->withArgs(fn ($e) => $e instanceof EmailDeliveryException && ! $e->retryable);

        $this->jobFor($this->notification($this->user()), $queueJob)->handle(app(EmailService::class));

        Http::assertSentCount(1);
    }

    public function test_the_job_succeeds_quietly_on_a_2xx_on_a_worker(): void
    {
        Http::fake(['*' => Http::response(['ok' => true])]);
        $queueJob = $this->workerJob();
        $queueJob->shouldNotReceive('fail');

        $this->jobFor($this->notification($this->user()), $queueJob)->handle(app(EmailService::class));

        Http::assertSentCount(1);
    }

    public function test_the_job_never_throws_when_run_synchronously(): void
    {
        Http::fake(['*' => Http::response('boom', 500)]);
        $sync = new SyncJob(app(), '{}', 'sync', 'default');

        // dispatchSync / dispatchAfterResponse run inside a user request.
        $this->jobFor($this->notification($this->user()), $sync)->handle(app(EmailService::class));

        Http::assertSentCount(1);
        $this->addToAssertionCount(1);
    }

    public function test_the_job_never_throws_when_called_without_a_queue_job(): void
    {
        Http::fake(['*' => Http::response('boom', 500)]);

        $this->jobFor($this->notification($this->user()))->handle(app(EmailService::class));

        Http::assertSentCount(1);
        $this->addToAssertionCount(1);
    }

    // ---- logging ------------------------------------------------------------------------

    public function test_a_non_2xx_logs_status_and_a_masked_address_but_no_body_or_recipient_list(): void
    {
        Http::fake(['*' => Http::response('PROVIDER-BODY-ECHOING-test-dummy-webxceed-key', 502)]);
        Log::spy();

        app(EmailService::class)->sendEmail('<p>Hi</p>', ['alice@example.com', 'bob@example.com'], 'Subject');

        Log::shouldHaveReceived('error')->withArgs(function ($message, $context) {
            return $message === 'Email API error'
                && $context === ['status' => 502, 'to' => 'a***@example.com'];
        })->once();

        $this->assertNothingSensitiveLogged(['PROVIDER-BODY', 'alice@example.com', 'bob@example.com', 'test-dummy-webxceed-key']);
    }

    public function test_a_connection_failure_logs_no_exception_message_and_a_masked_address(): void
    {
        Http::fake(['*' => fn () => throw new ConnectionException('cURL error 28 for https://crm.webxceed.com/api/send-email')]);
        Log::spy();

        app(EmailService::class)->sendEmail('<p>Hi</p>', 'carol@example.com', 'Subject');

        Log::shouldHaveReceived('error')->withArgs(function ($message, $context) {
            return $message === 'Email API exception'
                && $context === ['exception' => ConnectionException::class, 'to' => 'c***@example.com'];
        })->once();

        $this->assertNothingSensitiveLogged(['carol@example.com', 'cURL error']);
    }

    public function test_skip_logs_do_not_include_recipients(): void
    {
        Http::fake();
        Log::spy();

        config(['services.talimi_email.enabled' => false]);
        app(EmailService::class)->sendEmail('<p>Hi</p>', 'dave@example.com', 'Subject');
        config(['services.talimi_email.enabled' => true]);
        app(EmailService::class)->sendEmail('<p>Hi</p>', 'not-an-email', 'Subject');

        $this->assertNothingSensitiveLogged(['dave@example.com', 'not-an-email']);
    }

    public function test_mask_address(): void
    {
        $this->assertSame('r***@example.com', EmailService::maskAddress('reem@example.com'));
        $this->assertSame('***', EmailService::maskAddress('garbage'));
    }

    /** @param  array<int, string>  $needles */
    private function assertNothingSensitiveLogged(array $needles): void
    {
        foreach ($needles as $needle) {
            foreach (['error', 'warning', 'info', 'debug', 'notice'] as $level) {
                Log::shouldNotHaveReceived($level, [
                    Mockery::any(),
                    Mockery::on(fn ($context) => is_array($context) && str_contains(json_encode($context), $needle)),
                ]);
            }
        }
    }
}
