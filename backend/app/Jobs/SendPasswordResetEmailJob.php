<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\EmailService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Sends the password-reset email off the request.
 *
 * Sending inline made POST /auth/forgot-password wait for the SMTP transport (15 s when the mail
 * server is unreachable) only for addresses that have an account, which is both a slow response and
 * a timing signal that reveals which emails are registered. Queued, every request answers in the same
 * short time and a mail failure never reaches the caller.
 */
class SendPasswordResetEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public int $userId, public string $token) {}

    public function handle(EmailService $emails): void
    {
        $user = User::find($this->userId);
        if (! $user) {
            return;
        }

        if (! $emails->isConfigured()) {
            // Laravel mailer path. A transport failure is logged by class only (the message can carry
            // host or credential details) and retried by the queue.
            try {
                $user->notify(new ResetPassword($this->token));
            } catch (\Throwable $e) {
                Log::warning('Password reset email was not delivered', ['user_id' => $user->id, 'exception' => $e::class]);
                // On a real queue the retry policy applies; run inline (sync driver) it must never 500 the request.
                if ($this->job !== null && ! $this->job instanceof \Illuminate\Queue\Jobs\SyncJob) {
                    throw $e;
                }
            }

            return;
        }

        $url = (new ResetPassword($this->token))->toMail($user)->actionUrl;
        $minutes = (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire', 60);

        $sent = $emails->sendEmail(
            $emails->renderNotification($user, [
                'title' => 'Reset your password',
                'body' => "We received a request to reset your Talimi password. This link expires in {$minutes} minutes. "
                    .'If you did not request it, you can ignore this email.',
                'action_url' => $url,
                'action_label' => 'Reset password',
            ]),
            $user->email,
            'Reset your Talimi password',
        );

        if (! $sent) {
            Log::warning('Password reset email was not delivered', ['user_id' => $user->id]);
        }
    }
}
