<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\EmailService;
use Illuminate\Console\Command;

/** Verifies transactional email end to end: `php artisan talimi:test-email you@example.com`. */
class TestEmail extends Command
{
    protected $signature = 'talimi:test-email {email : Where to send the test}';

    protected $description = 'Send a test email through the Talimi email API and report the result';

    public function handle(EmailService $email): int
    {
        $address = $this->argument('email');

        $this->line('Endpoint: '.config('services.talimi_email.endpoint'));
        $this->line('Enabled:  '.(config('services.talimi_email.enabled') ? 'yes' : 'no'));
        $this->line('Delivery: '.(config('services.talimi_email.queue')
            ? 'queued (needs `php artisan queue:work`)'
            : 'in-process (no worker needed)'));

        if (! config('services.talimi_email.enabled')) {
            $this->warn('TALIMI_EMAIL_ENABLED is false — nothing will be sent.');

            return self::FAILURE;
        }

        $user = User::where('email', $address)->first()
            ?? new User(['name' => 'there', 'email' => $address, 'locale' => 'en']);

        $this->newLine();
        $this->info('Sending to '.$address.' …');

        $email->sendToUser($user, 'Talimi email test', [
            'title' => 'Your email setup works',
            'body' => 'This test was sent from the Talimi backend. If you can read this, notification emails are configured correctly.',
            'action_url' => '/dashboard',
            'action_label' => 'Open Talimi',
        ]);

        $this->info('Request sent. Check the inbox, and storage/logs for any "Email API error" line.');

        return self::SUCCESS;
    }
}
