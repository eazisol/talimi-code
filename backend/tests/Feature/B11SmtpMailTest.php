<?php

namespace Tests\Feature;

use App\Jobs\SendNotificationEmailJob;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Tests\TestCase;

/**
 * Batch 11 SMTP: the Laravel mailer (password-reset path when the CRM channel is off).
 * Array mailer and a fake failing transport only; no network, no real credentials.
 */
class B11SmtpMailTest extends TestCase
{
    use RefreshDatabase;

    private const FAKE_SECRET = 'fake-smtp-secret-do-not-log';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.frontend_url' => 'https://app.talimi.test',
            'services.talimi_email.enabled' => false,
            'mail.from.address' => 'mail@eazisols.com',
            'mail.from.name' => 'Talimi',
        ]);
    }

    public function test_port_587_with_no_scheme_is_plain_smtp_which_starttls_upgrades(): void
    {
        config([
            'mail.mailers.smtp.host' => 'mail.eazisols.com',
            'mail.mailers.smtp.port' => 587,
            'mail.mailers.smtp.scheme' => null,
            'mail.mailers.smtp.username' => 'eazisol-talimi',
            'mail.mailers.smtp.password' => self::FAKE_SECRET,
        ]);

        $transport = Mail::mailer('smtp')->getSymfonyTransport();

        // "smtp" scheme = connect in clear text, then STARTTLS (Symfony auto_tls); "smtps" would be implicit TLS (465).
        $this->assertSame('smtp://mail.eazisols.com:587', (string) $transport);
        $this->assertSame(15, config('mail.mailers.smtp.timeout'));
    }

    public function test_reset_mail_has_the_configured_sender_and_subject(): void
    {
        config(['mail.default' => 'array']);
        $user = User::factory()->create(['email' => 'owner@example.com']);

        $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])->assertOk();

        $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $email = $messages[0]->getOriginalMessage();
        $this->assertSame('mail@eazisols.com', $email->getFrom()[0]->getAddress());
        $this->assertSame('Talimi', $email->getFrom()[0]->getName());
        $this->assertSame('Reset your password', $email->getSubject());
        $this->assertSame('owner@example.com', $email->getTo()[0]->getAddress());
    }

    public function test_a_transport_failure_is_generic_and_never_logs_the_secret(): void
    {
        Mail::extend('boom', fn (): TransportInterface => new class extends AbstractTransport
        {
            protected function doSend(SentMessage $message): void
            {
                throw new TransportException('Authentication failed for eazisol-talimi:'.B11SmtpMailTest::class);
            }

            public function __toString(): string
            {
                return 'boom://';
            }
        });
        config(['mail.default' => 'boom', 'mail.mailers.boom' => ['transport' => 'boom']]);
        config(['mail.mailers.smtp.password' => self::FAKE_SECRET]);
        Log::spy();

        $user = User::factory()->create(['email' => 'known@example.com']);

        $known = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'known@example.com']);
        $unknown = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'nobody@example.com']);

        $known->assertOk()->assertExactJson(['message' => 'Reset link sent']);
        $unknown->assertOk()->assertExactJson(['message' => 'Reset link sent']);

        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message, $context = []) => $message === 'Password reset email was not delivered'
                && ($context['exception'] ?? null) === TransportException::class)
            ->once();

        foreach (['error', 'warning', 'info', 'debug', 'notice'] as $level) {
            foreach ([self::FAKE_SECRET, 'Authentication failed', $user->email] as $needle) {
                Log::shouldNotHaveReceived($level, [
                    \Mockery::any(),
                    \Mockery::on(fn ($context) => is_array($context) && str_contains(json_encode($context), $needle)),
                ]);
            }
        }
    }

    public function test_the_queued_notification_email_job_keeps_its_retry_policy(): void
    {
        $job = (new \ReflectionClass(SendNotificationEmailJob::class))->getDefaultProperties();

        $this->assertSame(3, $job['tries']);
        $this->assertSame(30, $job['backoff']);
        $this->assertSame(60, $job['timeout']);
    }
}
