<?php

namespace App\Services;

use App\Exceptions\GoogleApiException;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GoogleService
{
    public const LOGIN_SCOPES = ['openid', 'profile', 'email'];

    public const DRIVE_SCOPES = [
        'https://www.googleapis.com/auth/drive.readonly',
    ];

    public const CALENDAR_SCOPES = [
        'https://www.googleapis.com/auth/calendar.events',
    ];

    private const CALENDAR_API = 'https://www.googleapis.com/calendar/v3';

    /**
     * Every Google call is bounded. A sync makes many calls in a row, so an
     * unbounded one lets a single slow response push the whole request past the
     * web server's read timeout — which the browser then reports as a 502.
     */
    private const CONNECT_TIMEOUT = 5;

    private const REQUEST_TIMEOUT = 15;

    /**
     * Persist the OAuth tokens returned by Google on the user record.
     * Tokens are stored encrypted — never as plaintext columns.
     */
    public function storeTokens(User $user, ?string $accessToken, ?string $refreshToken, ?int $expiresIn, array $scopes = []): void
    {
        $payload = [];

        if ($accessToken) {
            $payload['google_access_token'] = Crypt::encryptString($accessToken);
            $payload['google_token_expires_at'] = now()->addSeconds(max(60, (int) $expiresIn) - 30);
        }

        // Google only returns a refresh token on the first consent (or with prompt=consent).
        if ($refreshToken) {
            $payload['google_refresh_token'] = Crypt::encryptString($refreshToken);
        }

        if ($scopes) {
            $payload['google_scopes'] = array_values(array_unique(array_merge($user->google_scopes ?? [], $scopes)));
        }

        if ($payload) {
            $user->forceFill($payload)->save();
        }
    }

    public function hasDriveAccess(User $user): bool
    {
        return $this->hasScopes($user, self::DRIVE_SCOPES);
    }

    public function hasCalendarAccess(User $user): bool
    {
        return $this->hasScopes($user, self::CALENDAR_SCOPES);
    }

    private function hasScopes(User $user, array $scopes): bool
    {
        if (! $user->google_refresh_token) {
            return false;
        }

        return (bool) array_intersect($user->google_scopes ?? [], $scopes);
    }

    /**
     * Returns a usable access token, refreshing it through Google when expired.
     */
    public function accessTokenFor(User $user): string
    {
        if ($user->google_access_token && $user->google_token_expires_at && $user->google_token_expires_at->isFuture()) {
            return Crypt::decryptString($user->google_access_token);
        }

        if (! $user->google_refresh_token) {
            throw GoogleApiException::notConnected();
        }

        try {
            $response = Http::asForm()
                ->connectTimeout(self::CONNECT_TIMEOUT)
                ->timeout(self::REQUEST_TIMEOUT)
                ->post('https://oauth2.googleapis.com/token', [
                    'client_id' => config('services.google.client_id'),
                    'client_secret' => config('services.google.client_secret'),
                    'refresh_token' => Crypt::decryptString($user->google_refresh_token),
                    'grant_type' => 'refresh_token',
                ]);
        } catch (ConnectionException $e) {
            throw GoogleApiException::unavailable($e);
        }

        if (! $response->successful()) {
            // invalid_grant means the user revoked Talimi in their Google account
            // or the token aged out. Keeping the dead credentials would leave the
            // UI claiming "connected" while every sync fails, so clear them.
            if ((string) $response->json('error') === 'invalid_grant') {
                $this->forgetCredentials($user);

                throw GoogleApiException::reconnectRequired();
            }

            throw $response->serverError()
                ? GoogleApiException::unavailable()
                : GoogleApiException::failed('token refresh returned '.$response->status());
        }

        $data = $response->json();
        $this->storeTokens($user, $data['access_token'] ?? null, $data['refresh_token'] ?? null, $data['expires_in'] ?? 3600);

        return $data['access_token'];
    }

    /**
     * Disconnect one Google feature. The shared OAuth grant is only revoked once
     * the last feature is gone — disconnecting Drive must not break Calendar.
     */
    public function revoke(User $user, array $scopes = self::DRIVE_SCOPES): void
    {
        $remaining = array_values(array_diff($user->google_scopes ?? [], $scopes));
        $featureScopes = array_merge(self::DRIVE_SCOPES, self::CALENDAR_SCOPES);
        $stillConnected = (bool) array_intersect($remaining, $featureScopes);

        if (! $stillConnected && $user->google_refresh_token) {
            try {
                Http::asForm()->post('https://oauth2.googleapis.com/revoke', [
                    'token' => Crypt::decryptString($user->google_refresh_token),
                ]);
            } catch (\Throwable) {
                // Revocation is best-effort; local credentials are cleared regardless.
            }
        }

        $payload = ['google_scopes' => $remaining];

        if (! $stillConnected) {
            $payload['google_refresh_token'] = null;
            $payload['google_access_token'] = null;
            $payload['google_token_expires_at'] = null;
        }

        $user->forceFill($payload)->save();
    }

    /**
     * List Drive files for the user, optionally filtered by a search term or folder.
     */
    public function listFiles(User $user, ?string $search = null, ?string $folderId = null, int $pageSize = 50): array
    {
        $clauses = ['trashed = false'];

        if ($search) {
            $clauses[] = "name contains '".str_replace("'", "\\'", $search)."'";
        }

        if ($folderId) {
            $clauses[] = "'".str_replace("'", "\\'", $folderId)."' in parents";
        }

        $response = Http::withToken($this->accessTokenFor($user))
            ->connectTimeout(self::CONNECT_TIMEOUT)
            ->timeout(self::REQUEST_TIMEOUT)
            ->get('https://www.googleapis.com/drive/v3/files', [
                'q' => implode(' and ', $clauses),
                'pageSize' => max(1, min($pageSize, 100)),
                'orderBy' => 'folder,modifiedTime desc',
                'fields' => 'files(id,name,mimeType,size,modifiedTime,iconLink,webViewLink,owners(displayName,me))',
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('GOOGLE_DRIVE_ERROR: '.$response->body());
        }

        return array_map(fn (array $file) => $this->transformFile($file), $response->json('files', []));
    }

    /** Drops the shared Google grant. The account keeps its google_id for login. */
    private function forgetCredentials(User $user): void
    {
        $user->forceFill([
            'google_refresh_token' => null,
            'google_access_token' => null,
            'google_token_expires_at' => null,
            'google_scopes' => [],
        ])->save();
    }

    /** A Calendar request with bounded time and a classified failure. */
    private function calendarCall(User $user, callable $send, array $allow = []): Response
    {
        $request = Http::withToken($this->accessTokenFor($user))
            ->connectTimeout(self::CONNECT_TIMEOUT)
            ->timeout(self::REQUEST_TIMEOUT);

        try {
            /** @var Response $response */
            $response = $send($request);
        } catch (ConnectionException $e) {
            throw GoogleApiException::unavailable($e);
        }

        if ($response->successful() || in_array($response->status(), $allow, true)) {
            return $response;
        }

        throw $this->calendarFailure($user, $response);
    }

    /** Turns a Google error response into the right kind of failure. */
    private function calendarFailure(User $user, Response $response): GoogleApiException
    {
        $status = $response->status();
        $reason = (string) $response->json('error.errors.0.reason', '');

        if ($status === 401 || in_array($reason, ['authError', 'insufficientPermissions'], true)) {
            $this->forgetCredentials($user);

            return GoogleApiException::reconnectRequired();
        }

        // Google signals throttling as 429, and also as 403 with these reasons.
        if ($status === 429 || in_array($reason, ['rateLimitExceeded', 'userRateLimitExceeded', 'quotaExceeded'], true)) {
            $retryAfter = (int) $response->header('Retry-After');

            return GoogleApiException::rateLimited($retryAfter > 0 ? $retryAfter : null);
        }

        if ($status >= 500) {
            return GoogleApiException::unavailable();
        }

        return GoogleApiException::failed($status.' '.mb_substr($response->body(), 0, 300));
    }

    /**
     * Events on the user's primary calendar between two instants.
     * Recurring events are expanded (singleEvents) so each occurrence is its own row.
     *
     * Paging stops at $stopAt (an epoch from microtime) so a calendar with many
     * pages can never hold an HTTP request open past its deadline.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listCalendarEvents(User $user, CarbonInterface $from, CarbonInterface $to, ?float $stopAt = null, ?bool &$truncated = null): array
    {
        $events = [];
        $pageToken = null;
        $truncated = false;

        do {
            $response = $this->calendarCall($user, fn (PendingRequest $http) => $http
                ->get(self::CALENDAR_API.'/calendars/primary/events', array_filter([
                    'timeMin' => $from->toRfc3339String(),
                    'timeMax' => $to->toRfc3339String(),
                    'singleEvents' => 'true',
                    'orderBy' => 'startTime',
                    'maxResults' => 250,
                    'showDeleted' => 'false',
                    'pageToken' => $pageToken,
                ])));

            $events = array_merge($events, $response->json('items', []));
            $pageToken = $response->json('nextPageToken');

            // Callers must know the listing is partial: it is not evidence that
            // the events they did not see have been deleted.
            if ($pageToken && $stopAt !== null && microtime(true) >= $stopAt) {
                $truncated = true;
                break;
            }
        } while ($pageToken && count($events) < 2500);

        if ($pageToken) {
            $truncated = true;
        }

        return $events;
    }

    /** @return string the created event id */
    public function createCalendarEvent(User $user, array $event): string
    {
        $response = $this->calendarCall($user, fn (PendingRequest $http) => $http
            ->post(self::CALENDAR_API.'/calendars/primary/events', $event));

        return (string) $response->json('id');
    }

    /** Returns false when the event no longer exists on Google's side. */
    public function updateCalendarEvent(User $user, string $eventId, array $event): bool
    {
        $response = $this->calendarCall(
            $user,
            fn (PendingRequest $http) => $http
                ->patch(self::CALENDAR_API.'/calendars/primary/events/'.rawurlencode($eventId), $event),
            allow: [404, 410],
        );

        return ! in_array($response->status(), [404, 410], true);
    }

    public function deleteCalendarEvent(User $user, string $eventId): void
    {
        // Already gone is a success for our purposes.
        $this->calendarCall(
            $user,
            fn (PendingRequest $http) => $http
                ->delete(self::CALENDAR_API.'/calendars/primary/events/'.rawurlencode($eventId)),
            allow: [404, 410],
        );
    }

    private function transformFile(array $file): array
    {
        $owner = $file['owners'][0] ?? null;

        return [
            'id' => $file['id'],
            'name' => $file['name'],
            'kind' => $this->kindFor($file['mimeType'] ?? ''),
            'mime' => $file['mimeType'] ?? null,
            'size' => isset($file['size']) ? (int) $file['size'] : null,
            'modified_at' => $file['modifiedTime'] ?? null,
            'owner' => ($owner['me'] ?? false) ? 'You' : ($owner['displayName'] ?? 'Shared'),
            'web_view_link' => $file['webViewLink'] ?? null,
        ];
    }

    private function kindFor(string $mime): string
    {
        return match (true) {
            $mime === 'application/vnd.google-apps.folder' => 'folder',
            $mime === 'application/vnd.google-apps.document' => 'doc',
            $mime === 'application/vnd.google-apps.spreadsheet' => 'sheet',
            $mime === 'application/vnd.google-apps.presentation' => 'slide',
            $mime === 'application/pdf' => 'pdf',
            str_starts_with($mime, 'image/') => 'image',
            str_contains($mime, 'word') => 'doc',
            str_contains($mime, 'sheet') || str_contains($mime, 'excel') => 'sheet',
            default => 'file',
        };
    }
}
