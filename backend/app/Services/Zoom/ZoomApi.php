<?php

namespace App\Services\Zoom;

use App\Integrations\Security\EndpointGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;

/**
 * Thin Zoom REST client (Server-to-Server OAuth). It receives its credentials explicitly so the Integration
 * Registry can test CANDIDATE values; application code builds it with {@see self::fromConfig()} which reads
 * config('services.zoom.*') only (the resolver fills it). Every request goes through EndpointGuard.
 *
 * Never log or return the access token, the client secret or a meeting's host start URL.
 */
class ZoomApi
{
    public const HOSTS = ['zoom.us', 'api.zoom.us'];

    public function __construct(
        private readonly string $accountId,
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly string $apiUrl = 'https://api.zoom.us/v2',
        private readonly string $oauthUrl = 'https://zoom.us/oauth/token',
        private readonly int $timeout = 20,
        private readonly ?EndpointGuard $guard = null,
    ) {
    }

    public static function fromConfig(): self
    {
        return new self(
            (string) config('services.zoom.account_id', ''),
            (string) config('services.zoom.client_id', ''),
            (string) config('services.zoom.client_secret', ''),
            rtrim((string) config('services.zoom.api_url', 'https://api.zoom.us/v2'), '/'),
            (string) config('services.zoom.oauth_url', 'https://zoom.us/oauth/token'),
            (int) config('services.zoom.timeout', 20),
        );
    }

    public static function isConfigured(): bool
    {
        return (bool) config('services.zoom.enabled')
            && config('services.zoom.account_id') !== ''
            && config('services.zoom.client_id') !== ''
            && config('services.zoom.client_secret') !== '';
    }

    private function guard(): EndpointGuard
    {
        return $this->guard ?? app(EndpointGuard::class);
    }

    /** @return array{access_token: string, expires_in: int, scope: string} */
    public function token(bool $fresh = false): array
    {
        $key = 'zoom:s2s-token:'.hash('sha256', $this->accountId.'|'.$this->clientId.'|'.$this->clientSecret);
        if (! $fresh && is_array($cached = Cache::get($key))) {
            return $cached;
        }
        $response = $this->guard()->client($this->oauthUrl, self::HOSTS)
            ->withBasicAuth($this->clientId, $this->clientSecret)
            ->asForm()->timeout($this->timeout)
            ->post($this->oauthUrl, ['grant_type' => 'account_credentials', 'account_id' => $this->accountId]);
        if (! $response->successful() || ! is_string($response->json('access_token'))) {
            throw new ZoomApiException('Zoom refused the credentials.', $response->status(), $this->reason($response));
        }
        $data = [
            'access_token' => (string) $response->json('access_token'),
            'expires_in' => (int) $response->json('expires_in', 3600),
            'scope' => (string) $response->json('scope', ''),
        ];
        // Refresh a little early so a token never expires mid-request.
        Cache::put($key, $data, max(60, $data['expires_in'] - 120));

        return $data;
    }

    public function forgetToken(): void
    {
        Cache::forget('zoom:s2s-token:'.hash('sha256', $this->accountId.'|'.$this->clientId.'|'.$this->clientSecret));
    }

    /** @param array<string,mixed> $body */
    public function request(string $method, string $path, array $query = [], array $body = []): Response
    {
        $url = rtrim($this->apiUrl, '/').'/'.ltrim($path, '/');
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $token = $this->token($attempt > 0)['access_token'];
            $http = $this->guard()->client($url, self::HOSTS)->withToken($token)->acceptJson()->timeout($this->timeout);
            $response = match (strtoupper($method)) {
                'GET' => $http->get($url, $query),
                'POST' => $http->post($url.($query ? '?'.http_build_query($query) : ''), $body),
                'PATCH' => $http->patch($url, $body),
                'DELETE' => $http->delete($url, $query),
                default => throw new \InvalidArgumentException('Unsupported method.'),
            };
            // An expired/revoked token is recovered once by fetching a new one.
            if ($response->status() === 401 && $attempt === 0) {
                $this->forgetToken();

                continue;
            }
            if ($response->status() === 429) {
                $wait = min(5, max(1, (int) $response->header('Retry-After')));
                throw new ZoomApiException('Zoom rate limit reached.', 429, 'rate_limited', $wait);
            }

            return $response;
        }

        return $response;
    }

    /**
     * Creates a real Zoom meeting. $type 2 = scheduled, 1 = instant.
     *
     * @param  array<string,mixed>  $settings
     * @return array{id: string, uuid: string, host_id: string, join_url: string, start_url: string, start_time: ?string, duration: int, timezone: ?string}
     */
    public function createMeeting(string $hostEmail, string $topic, ?string $startTimeUtc, int $duration, string $timezone = 'UTC', array $settings = [], bool $instant = false): array
    {
        $body = [
            'topic' => mb_substr($topic, 0, 200),
            'type' => $instant ? 1 : 2,
            'duration' => $duration,
            'timezone' => $timezone,
            'settings' => array_merge([
                'join_before_host' => false, 'waiting_room' => true, 'host_video' => true, 'participant_video' => true,
                'approval_type' => 2, 'auto_recording' => 'none', 'mute_upon_entry' => true,
            ], $settings),
        ];
        if (! $instant && $startTimeUtc !== null) {
            $body['start_time'] = $startTimeUtc;
        }
        $response = $this->request('POST', 'users/'.rawurlencode($hostEmail).'/meetings', [], $body);
        if (! $response->successful()) {
            throw new ZoomApiException('Zoom could not create the meeting.', $response->status(), $this->reason($response));
        }
        $j = $response->json();

        return [
            'id' => (string) ($j['id'] ?? ''), 'uuid' => (string) ($j['uuid'] ?? ''), 'host_id' => (string) ($j['host_id'] ?? ''),
            'join_url' => (string) ($j['join_url'] ?? ''), 'start_url' => (string) ($j['start_url'] ?? ''),
            'start_time' => $j['start_time'] ?? null, 'duration' => (int) ($j['duration'] ?? $duration), 'timezone' => $j['timezone'] ?? $timezone,
        ];
    }

    /** @param array<string,mixed> $fields Zoom meeting fields to change (start_time, duration, timezone, topic). */
    public function updateMeeting(string $meetingId, array $fields): void
    {
        $response = $this->request('PATCH', 'meetings/'.rawurlencode($meetingId), [], $fields);
        if ($response->status() !== 204 && ! $response->successful()) {
            throw new ZoomApiException('Zoom could not update the meeting.', $response->status(), $this->reason($response));
        }
    }

    /** Turns cloud auto-recording on or off for one meeting ('cloud' only ever after the student consented). */
    public function setAutoRecording(string $meetingId, string $mode): void
    {
        $this->updateMeeting($meetingId, ['settings' => ['auto_recording' => $mode === 'cloud' ? 'cloud' : 'none']]);
    }

    /** @return array<string,mixed> Zoom's recording detail of one meeting (metadata only: file list, sizes, share_url presence). */
    public function recordingDetail(string $meetingIdOrUuid): array
    {
        // A UUID that starts with "/" or contains "//" must be double-encoded (Zoom documentation).
        $id = (str_starts_with($meetingIdOrUuid, '/') || str_contains($meetingIdOrUuid, '//')) ? rawurlencode(rawurlencode($meetingIdOrUuid)) : rawurlencode($meetingIdOrUuid);
        $response = $this->request('GET', 'meetings/'.$id.'/recordings');
        if (! $response->successful()) {
            throw new ZoomApiException('Zoom could not read the recording.', $response->status(), $this->reason($response));
        }

        return (array) $response->json();
    }

    /**
     * Opens one recording file for streaming through Talimi. The Zoom link and token never leave the server. Zoom may redirect to
     * its CDN: that single redirect is followed here and only to a zoom.us host.
     *
     * @return array{status: int, headers: array<string,string>, body: \Psr\Http\Message\StreamInterface}
     */
    public function openDownload(string $downloadUrl, ?string $range = null): array
    {
        $token = $this->token()['access_token'];
        $headers = $range && preg_match('/^bytes=\d*-\d*$/', $range) ? ['Range' => $range] : [];
        $url = $downloadUrl;
        for ($hop = 0; $hop < 2; $hop++) {
            $response = $this->guard()->client($url, ['zoom.us', '*.zoom.us'])->withHeaders($headers)->withOptions(['stream' => true])
                ->when($hop === 0, fn ($r) => $r->withToken($token))->timeout(60)->get($url);
            if ($response->redirect() && ($location = $response->header('Location'))) {
                $url = $location;

                continue;
            }
            if (! $response->successful()) {
                throw new ZoomApiException('Zoom could not give the recording file.', $response->status(), $this->reason($response));
            }
            $keep = [];
            foreach (['Content-Type', 'Content-Length', 'Content-Range', 'Accept-Ranges'] as $h) {
                if ($response->header($h) !== '') {
                    $keep[$h] = $response->header($h);
                }
            }

            return ['status' => $response->status(), 'headers' => $keep, 'body' => $response->toPsrResponse()->getBody()];
        }
        throw new ZoomApiException('Zoom redirected too many times.', 502, 'redirect');
    }

    public function deleteMeeting(string $meetingId): bool
    {
        $response = $this->request('DELETE', 'meetings/'.rawurlencode($meetingId), ['schedule_for_reminder' => 'false', 'cancel_meeting_reminder' => 'false']);

        return $response->status() === 204 || $response->status() === 404;
    }

    /** @return array<string,mixed> */
    public function getMeeting(string $meetingId): array
    {
        $response = $this->request('GET', 'meetings/'.rawurlencode($meetingId));
        if (! $response->successful()) {
            throw new ZoomApiException('Zoom could not read the meeting.', $response->status(), $this->reason($response));
        }

        return (array) $response->json();
    }

    /** @return array<string,mixed> */
    public function listRecordings(string $hostEmail, string $from, string $to): array
    {
        $response = $this->request('GET', 'users/'.rawurlencode($hostEmail).'/recordings', ['from' => $from, 'to' => $to, 'page_size' => 30]);
        if (! $response->successful()) {
            throw new ZoomApiException('Zoom could not list recordings.', $response->status(), $this->reason($response));
        }

        return (array) $response->json();
    }

    /** Returns the Zoom account's concurrent-meeting-relevant info for a host (licence type: 1 basic, 2 licensed). */
    public function getUser(string $hostEmail): array
    {
        $response = $this->request('GET', 'users/'.rawurlencode($hostEmail));
        if (! $response->successful()) {
            throw new ZoomApiException('Zoom could not read the host user.', $response->status(), $this->reason($response));
        }

        return (array) $response->json();
    }

    private function reason(Response $response): string
    {
        $code = $response->json('code');
        $message = (string) $response->json('message', $response->json('reason', ''));

        return mb_substr(trim(($code ? $code.': ' : '').$message), 0, 160);
    }

    /** Zoom signs `v0:{timestamp}:{raw body}` with the webhook secret token (hex HMAC-SHA256, prefixed "v0="). */
    public static function webhookSignature(string $secret, string $timestamp, string $rawBody): string
    {
        return 'v0='.hash_hmac('sha256', 'v0:'.$timestamp.':'.$rawBody, $secret);
    }

    /** Answer to Zoom's `endpoint.url_validation` challenge. */
    public static function validationToken(string $secret, string $plainToken): string
    {
        return hash_hmac('sha256', $plainToken, $secret);
    }

    public static function isTimeout(\Throwable $e): bool
    {
        return $e instanceof ConnectionException && str_contains(strtolower($e->getMessage()), 'timed out');
    }
}
