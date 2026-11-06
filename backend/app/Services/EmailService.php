<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\View;

/**
 * Every outgoing Talimi email goes through the WebXceed CRM endpoint. This is
 * deliberately not a Laravel mail driver — do not reintroduce Mail::.
 */
class EmailService
{
    /**
     * Post one email to the CRM API.
     *
     * @param  string  $content  HTML body.
     * @param  string|array  $to  One address or a list of them.
     */
    public function sendEmail($content, $to, $subject): void
    {
        if (! config('services.talimi_email.enabled')) {
            Log::info('Email suppressed (talimi_email disabled)', ['subject' => $subject, 'to' => $to]);

            return;
        }

        if (blank(config('services.talimi_email.api_key'))) {
            Log::warning('Email skipped — TALIMI_EMAIL_API_KEY is not configured', ['subject' => $subject]);

            return;
        }

        $recipients = collect((array) $to)
            ->map(fn ($address) => trim((string) $address))
            ->filter(fn ($address) => filter_var($address, FILTER_VALIDATE_EMAIL) !== false)
            ->unique()
            ->values();

        if ($recipients->isEmpty()) {
            Log::warning('Email skipped — no valid recipient', ['subject' => $subject, 'to' => $to]);

            return;
        }

        $payload = [
            'api_key' => config('services.talimi_email.api_key'),
            'subject' => $subject,
            'content' => $content,
            'recipients' => is_array($to) ? $recipients->all() : $recipients->first(),
            'from' => config('services.talimi_email.from'),
            'from_name' => config('services.talimi_email.from_name'),
        ];

        try {
            $response = Http::acceptJson()
                ->timeout((int) config('services.talimi_email.timeout', 15))
                ->withHeaders(['Content-Type' => 'application/json'])
                ->post(config('services.talimi_email.endpoint'), $payload);

            if (! $response->successful()) {
                Log::error('Email API error', ['status' => $response->status(), 'body' => $response->body()]);
            }
        } catch (\Exception $e) {
            Log::error('Email API exception', ['message' => $e->getMessage()]);
        }
    }

    /**
     * Render the branded notification template and send it to one user.
     *
     * @param  array{title: string, body: ?string, action_url: ?string, action_label: ?string}  $message
     */
    public function sendToUser(User $user, string $subject, array $message): void
    {
        if (! $user->email) {
            return;
        }

        $this->sendEmail($this->renderNotification($user, $message), $user->email, $subject);
    }

    /** @param  array<string, mixed>  $message */
    public function renderNotification(User $user, array $message): string
    {
        $locale = in_array($user->locale, ['en', 'ar', 'he'], true) ? $user->locale : 'en';

        return View::make('emails.notification', [
            'user' => $user,
            'title' => $message['title'] ?? 'Talimi',
            'body' => $message['body'] ?? null,
            'actionUrl' => $this->absoluteUrl($message['action_url'] ?? null),
            'actionLabel' => $message['action_label'] ?? 'Open Talimi',
            'dir' => $locale === 'en' ? 'ltr' : 'rtl',
            'locale' => $locale,
        ])->render();
    }

    /** Turns an in-app path such as /summaries/12 into a link a mail client can follow. */
    public function absoluteUrl(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        return rtrim((string) config('app.frontend_url'), '/').'/'.ltrim($path, '/');
    }
}
