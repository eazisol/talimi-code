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
use Illuminate\Support\Facades\Log;

class GoogleService
{
    public const LOGIN_SCOPES = ['openid', 'profile', 'email'];

    public const DRIVE_SCOPES = [
        'https://www.googleapis.com/auth/drive.readonly',
    ];

    public const CALENDAR_SCOPES = [
        'https://www.googleapis.com/auth/calendar.events',
    ];

    /** Google's real endpoints; each can be pointed elsewhere through config (local stubs). */
    public const DEFAULT_API_BASE = 'https://www.googleapis.com';

    public const DEFAULT_TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public const DEFAULT_REVOKE_URL = 'https://oauth2.googleapis.com/revoke';

    public const DEFAULT_AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

    public static function apiBase(): string
    {
        return rtrim((string) config('services.google.api_base', self::DEFAULT_API_BASE), '/');
    }

    private static function calendarApi(): string
    {
        return self::apiBase().'/calendar/v3';
    }

    /**
     * Every Google call is bounded. A sync makes many calls in a row, so an
     * unbounded one lets a single slow response push the whole request past the
     * web server's read timeout — which the browser then reports as a 502.
     */
    private const CONNECT_TIMEOUT = 5;

    private const REQUEST_TIMEOUT = 15;

    /** Drive media download can be large; keep well above the metadata timeout. */
    private const DOWNLOAD_TIMEOUT = 600;

    /**
     * Persist the OAuth tokens returned by Google on the user record.
     * Tokens are stored encrypted — never as plaintext columns.
     */
    public function storeTokens(User $user, ?string $accessToken, ?string $refreshToken, ?int $expiresIn, array $scopes = [], ?string $googleEmail = null): void
    {
        $payload = [];

        // The address of the Google account that granted access. It can differ
        // from the Talimi login email, so the UI must not assume they match.
        if ($googleEmail) {
            $payload['google_email'] = mb_strtolower(trim($googleEmail));
        }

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
    public function accessTokenFor(User $user, bool $forceRefresh = false): string
    {
        if (! $forceRefresh && $user->google_access_token && $user->google_token_expires_at && $user->google_token_expires_at->isFuture()) {
            return Crypt::decryptString($user->google_access_token);
        }

        if (! $user->google_refresh_token) {
            throw GoogleApiException::notConnected();
        }

        try {
            $response = Http::asForm()
                ->connectTimeout(self::CONNECT_TIMEOUT)
                ->timeout(self::REQUEST_TIMEOUT)
                ->post((string) config('services.google.oauth_token_url', self::DEFAULT_TOKEN_URL), [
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
                $this->forgetCredentials($user, notify: true);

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
                $response = Http::asForm()
                    ->connectTimeout(self::CONNECT_TIMEOUT)
                    ->timeout(self::REQUEST_TIMEOUT)
                    ->post((string) config('services.google.oauth_revoke_url', self::DEFAULT_REVOKE_URL), [
                        'token' => Crypt::decryptString($user->google_refresh_token),
                    ]);

                if (! $response->successful()) {
                    Log::warning('Google token revocation was not accepted', [
                        'user_id' => $user->id,
                        'status' => $response->status(),
                    ]);
                }
            } catch (\Throwable $e) {
                // Revocation is best-effort; local credentials are cleared regardless,
                // so the state shown to the user is never ambiguous.
                Log::warning('Google token revocation failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);
            }
        }

        $payload = ['google_scopes' => $remaining];

        if (! $stillConnected) {
            $payload['google_refresh_token'] = null;
            $payload['google_access_token'] = null;
            $payload['google_token_expires_at'] = null;
            $payload['google_email'] = null;
        }

        $user->forceFill($payload)->save();
    }

    /**
     * Escape a value for use inside a single-quoted Drive query string.
     * Backslashes are escaped first; otherwise a trailing backslash plus quote
     * closes the literal early and lets the caller append their own clauses.
     */
    public static function escapeDriveQuery(string $value): string
    {
        $bs = chr(92);

        // strtr replaces in one pass, so the added backslashes are not re-escaped.
        return strtr($value, [$bs => $bs.$bs, "'" => $bs."'"]);
    }

    /**
     * One page of the user's Drive files, optionally filtered by a search term or
     * folder. Uses the same refresh-once-and-retry and failure classification as
     * Calendar, scoped to the Drive permission.
     *
     * @return array{files: array<int, array<string, mixed>>, next_page_token: ?string}
     */
    public function listFilesPage(User $user, ?string $search = null, ?string $folderId = null, int $pageSize = 50, ?string $pageToken = null): array
    {
        $clauses = ['trashed = false'];

        if ($search) {
            $clauses[] = "name contains '".self::escapeDriveQuery($search)."'";
        }

        if ($folderId) {
            $clauses[] = "'".self::escapeDriveQuery($folderId)."' in parents";
        }

        $response = $this->googleCall(
            $user,
            fn (PendingRequest $http) => $http->get(self::apiBase().'/drive/v3/files', array_filter([
                'q' => implode(' and ', $clauses),
                'pageSize' => max(1, min($pageSize, 100)),
                'pageToken' => $pageToken,
                'orderBy' => 'folder,modifiedTime desc',
                'fields' => 'nextPageToken,files(id,name,mimeType,size,modifiedTime,iconLink,webViewLink,owners(displayName,me))',
            ])),
            feature: 'drive',
        );

        return [
            'files' => array_map(fn (array $file) => $this->transformFile($file), $response->json('files', [])),
            'next_page_token' => $response->json('nextPageToken') ?: null,
        ];
    }

    /** First page only, kept for callers that do not page. */
    public function listFiles(User $user, ?string $search = null, ?string $folderId = null, int $pageSize = 50): array
    {
        return $this->listFilesPage($user, $search, $folderId, $pageSize)['files'];
    }

    /**
     * Metadata for one Drive file the user can read (id, name, mime, size).
     *
     * @return array{id: string, name: string, mimeType: ?string, size: ?int}
     */
    public function getDriveFileMeta(User $user, string $fileId): array
    {
        $response = $this->googleCall(
            $user,
            fn (PendingRequest $http) => $http->get(
                self::apiBase().'/drive/v3/files/'.rawurlencode($fileId),
                ['fields' => 'id,name,mimeType,size'],
            ),
            feature: 'drive',
        );

        $size = $response->json('size');

        return [
            'id' => (string) $response->json('id'),
            'name' => (string) $response->json('name', 'lecture'),
            'mimeType' => $response->json('mimeType'),
            'size' => is_numeric($size) ? (int) $size : null,
        ];
    }

    /**
     * Streams a Drive file's binary content to $destinationPath using alt=media.
     * Returns the number of bytes written. Caller must validate size/MIME first.
     */
    public function downloadDriveFile(User $user, string $fileId, string $destinationPath): int
    {
        $url = self::apiBase().'/drive/v3/files/'.rawurlencode($fileId).'?alt=media';

        $attempt = function (bool $forceRefresh) use ($user, $url, $destinationPath): Response {
            try {
                return Http::withToken($this->accessTokenFor($user, $forceRefresh))
                    ->connectTimeout(self::CONNECT_TIMEOUT)
                    ->timeout(self::DOWNLOAD_TIMEOUT)
                    ->withOptions(['sink' => $destinationPath])
                    ->get($url);
            } catch (ConnectionException $e) {
                throw GoogleApiException::unavailable($e);
            }
        };

        $response = $attempt(false);

        if ($response->status() === 401) {
            @unlink($destinationPath);
            $response = $attempt(true);
        }

        if (! $response->successful()) {
            @unlink($destinationPath);
            throw $this->calendarFailure($user, $response, 'drive');
        }

        clearstatcache(true, $destinationPath);
        $bytes = is_file($destinationPath) ? (int) filesize($destinationPath) : 0;

        if ($bytes <= 0) {
            @unlink($destinationPath);
            throw GoogleApiException::failed('Drive download returned an empty file');
        }

        return $bytes;
    }

    /** Drops the shared Google grant. The account keeps its google_id for login. */
    private function forgetCredentials(User $user, bool $notify = false): void
    {
        $hadGrant = (bool) $user->google_refresh_token;

        $user->forceFill([
            'google_refresh_token' => null,
            'google_access_token' => null,
            'google_token_expires_at' => null,
            'google_scopes' => [],
            'google_email' => null,
        ])->save();

        // Tell the person once, in the app, that the link is gone, instead of
        // leaving them to find a silently stale calendar.
        if ($hadGrant) {
            try {
                app(NotificationService::class)->create(
                    $user,
                    'google_disconnected',
                    'Google account disconnected',
                    // PROVIDER-X-4: providers have no Drive page; their calendar connection lives in Sessions.
                    $user->role === 'mentor'
                        ? 'Talimi lost access to your Google account, so Google Calendar has stopped working. Reconnect from Sessions > Connect Google Calendar.'
                        : 'Talimi lost access to your Google account, so Google Calendar and Drive have stopped working. Reconnect from your calendar or Drive page.',
                    $user->role === 'mentor' ? '/mentor/sessions' : '/calendar',
                );
            } catch (\Throwable $e) {
                Log::warning('Could not notify about a lost Google grant', ['user_id' => $user->id, 'error' => $e->getMessage()]);
            }
        }
    }

    /** A Calendar request with bounded time and a classified failure. */
    private function calendarCall(User $user, callable $send, array $allow = []): Response
    {
        return $this->googleCall($user, $send, $allow);
    }

    /** A Google request (Calendar or Drive) with bounded time and a classified failure. */
    private function googleCall(User $user, callable $send, array $allow = [], string $feature = 'calendar'): Response
    {
        $attempt = function (bool $forceRefresh) use ($user, $send): Response {
            $request = Http::withToken($this->accessTokenFor($user, $forceRefresh))
                ->connectTimeout(self::CONNECT_TIMEOUT)
                ->timeout(self::REQUEST_TIMEOUT);

            try {
                /** @var Response $response */
                $response = $send($request);
            } catch (ConnectionException $e) {
                throw GoogleApiException::unavailable($e);
            }

            return $response;
        };

        $response = $attempt(false);

        // An access token can die before its expiry (revoked session, clock
        // skew). Refresh once and retry; a second 401 means the grant itself
        // is gone and is handled below. This cannot loop: one retry only.
        if ($response->status() === 401) {
            $response = $attempt(true);
        }

        if ($response->successful() || in_array($response->status(), $allow, true)) {
            return $response;
        }

        throw $this->calendarFailure($user, $response, $feature);
    }

    /** Turns a Google error response into the right kind of failure. */
    private function calendarFailure(User $user, Response $response, string $feature = 'calendar'): GoogleApiException
    {
        $status = $response->status();
        $reason = (string) $response->json('error.errors.0.reason', '');

        if ($status === 401 || in_array($reason, ['authError', 'insufficientPermissions'], true)) {
            if ($feature === 'drive' && $status !== 401) {
                // Only the Drive permission is missing; Calendar may still be fine.
                $user->forceFill(['google_scopes' => array_values(array_diff($user->google_scopes ?? [], self::DRIVE_SCOPES))])->save();

                return GoogleApiException::reconnectRequired();
            }

            $this->forgetCredentials($user, notify: $feature === 'drive');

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
                ->get(self::calendarApi().'/calendars/primary/events', array_filter([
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
            ->post(self::calendarApi().'/calendars/primary/events', $event));

        return (string) $response->json('id');
    }

    /** Returns false when the event no longer exists on Google's side. */
    public function updateCalendarEvent(User $user, string $eventId, array $event): bool
    {
        $response = $this->calendarCall(
            $user,
            fn (PendingRequest $http) => $http
                ->patch(self::calendarApi().'/calendars/primary/events/'.rawurlencode($eventId), $event),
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
                ->delete(self::calendarApi().'/calendars/primary/events/'.rawurlencode($eventId)),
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
