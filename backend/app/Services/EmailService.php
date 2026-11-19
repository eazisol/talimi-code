<?php

namespace App\Services;

use App\Exceptions\EmailDeliveryException;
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
    /** True when the CRM integration is switched on and has an API key. */
    public function isConfigured(): bool
    {
        return (bool) config('services.talimi_email.enabled')
            && ! blank(config('services.talimi_email.api_key'));
    }

    /**
     * Post one email to the CRM API.
     *
     * By default this never throws, so synchronous user-facing request paths are
     * unaffected by a CRM outage. The queued job passes $throwOnFailure = true so
     * a non-2xx answer or a connection error surfaces as an EmailDeliveryException
     * and the queue can retry. Skips (disabled, no key, no valid recipient) never throw.
     *
     * @param  string  $content  HTML body.
     * @param  string|array  $to  One address or a list of them.
     * @return bool True only when the CRM accepted the message.
     *
     * @throws EmailDeliveryException only when $throwOnFailure is true
     */
    public function sendEmail($content, $to, $subject, bool $throwOnFailure = false): bool
    {
        if (! config('services.talimi_email.enabled')) {
            Log::info('Email suppressed (talimi_email disabled)', ['subject' => $subject]);

            return false;
        }

        if (blank(config('services.talimi_email.api_key'))) {
            Log::warning('Email skipped — TALIMI_EMAIL_API_KEY is not configured', ['subject' => $subject]);

            return false;
        }

        $recipients = collect((array) $to)
            ->map(fn ($address) => trim((string) $address))
            ->filter(fn ($address) => filter_var($address, FILTER_VALIDATE_EMAIL) !== false)
            ->unique()
            ->values();

        if ($recipients->isEmpty()) {
            Log::warning('Email skipped — no valid recipient', ['subject' => $subject]);

            return false;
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
                // Status and one masked address only: the response body can echo the
                // payload (API key, content) and the full recipient list is personal data.
                Log::error('Email API error', [
                    'status' => $response->status(),
                    'to' => self::maskAddress((string) $recipients->first()),
                ]);

                if ($throwOnFailure) {
                    throw EmailDeliveryException::forStatus($response->status());
                }

                return false;
            }

            return true;
        } catch (EmailDeliveryException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Email API exception', [
                'exception' => $e::class,
                'to' => self::maskAddress((string) $recipients->first()),
            ]);

            if ($throwOnFailure) {
                throw EmailDeliveryException::forConnectionFailure($e);
            }

            return false;
        }
    }

    /** "reem@example.com" becomes "r***@example.com". */
    public static function maskAddress(string $address): string
    {
        [$local, $domain] = array_pad(explode('@', $address, 2), 2, '');

        if ($domain === '') {
            return '***';
        }

        return mb_substr($local, 0, 1).'***@'.$domain;
    }

    /**
     * Render the branded notification template and send it to one user.
     *
     * @param  array{title: string, body: ?string, action_url: ?string, action_label: ?string}  $message
     */
    public function sendToUser(User $user, string $subject, array $message, bool $throwOnFailure = false): bool
    {
        if (! $user->email) {
            return false;
        }

        return $this->sendEmail($this->renderNotification($user, $message), $user->email, $subject, $throwOnFailure);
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
