<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Batch 9 / CM-B9 — thin HTTP client for Green API (green-api.com).
 *
 * All public methods go through Http::fake() in tests; no real HTTP calls are
 * made when the test suite runs. Live integration is BLOCKED until credentials
 * are supplied (idInstance + apiToken). The feature flag
 * WHATSAPP_INTEGRATION_ENABLED must also be true.
 *
 * API base URL pattern:
 *   https://api.green-api.com/waInstance{idInstance}/{method}/{apiToken}
 *
 * Key capability constraints (from Green API docs / client meeting 2026-11-25):
 *   - getChatHistory returns at most 1 000 messages per call; older history
 *     is NOT retrievable. The platform must NEVER promise unlimited archive.
 *   - downloadFile returns a time-limited pre-signed URL; store the bytes, not the URL.
 *   - listChats returns groups the instance is a member of; never collect groups
 *     without prior admin approval (gating is enforced in the webhook handler).
 */
class GreenApiClient
{
    private string $idInstance;
    private string $apiToken;
    private string $apiUrl;
    private int $timeout;

    public function __construct()
    {
        $this->idInstance = (string) config('services.whatsapp.id_instance', '');
        $this->apiToken   = (string) config('services.whatsapp.api_token', '');
        $this->apiUrl     = rtrim((string) config('services.whatsapp.api_url', 'https://api.green-api.com'), '/');
        $this->timeout    = (int) config('services.whatsapp.timeout', 30);
    }

    // -------------------------------------------------------------------------
    // Public API
    // -------------------------------------------------------------------------

    /**
     * Retrieve message history for a chat.
     *
     * IMPORTANT: Green API caps history at 1 000 messages per request. Older
     * messages are unavailable through this endpoint. Never claim full archive.
     *
     * @param  string  $chatId  JID such as "120363xxx@g.us"
     * @param  int     $count   Max messages to return (1–1000)
     * @return array<int, array<string, mixed>>
     *
     * @throws \RuntimeException on HTTP / network error
     */
    public function getChatHistory(string $chatId, int $count = 100): array
    {
        $count = max(1, min(1000, $count));

        $response = $this->send('getChatHistory', 'post', ['chatId' => $chatId, 'count' => $count]);

        $this->assertOk($response, 'getChatHistory');

        return $response->json() ?? [];
    }

    /**
     * Download a media file from a Green API message.
     *
     * Returns the raw binary content (string) so the caller can pass it to
     * FileService for storage. URLs are time-limited — download immediately,
     * do NOT store the URL as a permanent reference.
     *
     * @param  string  $chatId
     * @param  string  $idMessage
     * @return string  Raw file bytes
     *
     * @throws \RuntimeException on HTTP / network error
     */
    public function downloadFile(string $chatId, string $idMessage): string
    {
        $response = $this->send('downloadFile', 'post', ['chatId' => $chatId, 'idMessage' => $idMessage]);

        $this->assertOk($response, 'downloadFile');

        // Green API returns JSON with a "downloadUrl" on success
        $downloadUrl = $response->json('downloadUrl');

        if (! $downloadUrl) {
            throw new \RuntimeException('GreenApiClient: downloadFile returned no downloadUrl');
        }

        return $this->fetchMedia((string) $downloadUrl);
    }

    /**
     * Fetch a media URL that came from Green API. The destination goes through the shared SSRF guard (Green API
     * hosts only, https, no redirects, public addresses) and the size is capped, so a forged or poisoned
     * downloadUrl can never turn this into an internal-network request or a memory bomb.
     */
    public function fetchMedia(string $url, int $maxBytes = 20 * 1024 * 1024): string
    {
        $response = $this->guard()->client($url, \App\Integrations\Providers\GreenApiProvider::HOSTS)
            ->timeout($this->timeout)
            ->get($url);

        if (! $response->successful()) {
            throw new \RuntimeException("GreenApiClient: file download failed (status {$response->status()})");
        }
        $body = $response->body();
        if (strlen($body) > $maxBytes) {
            throw new \RuntimeException('GreenApiClient: file is larger than the allowed size');
        }

        return $body;
    }

    /**
     * List all chats (groups and contacts) the instance is part of.
     *
     * Returns the raw array from Green API. Admin must approve each group
     * via GroupCourseApproval before any data is surfaced to students.
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws \RuntimeException on HTTP / network error
     */
    public function listChats(): array
    {
        $response = $this->send('getChats', 'get');

        $this->assertOk($response, 'getChats');

        return $response->json() ?? [];
    }

    /**
     * The participants of one group: [{id: "972501234567@c.us", isAdmin: bool, isSuperAdmin: bool}, ...].
     * Used only for approved groups, to match verified students by phone number.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getGroupParticipants(string $groupId): array
    {
        $response = $this->send('getGroupData', 'post', ['groupId' => $groupId]);

        $this->assertOk($response, 'getGroupData');

        return (array) ($response->json('participants') ?? []);
    }

    /**
     * Sends a plain text message from the platform number (used for phone verification codes).
     *
     * @throws \RuntimeException on HTTP / network error
     */
    public function sendMessage(string $chatId, string $message): void
    {
        $response = $this->send('sendMessage', 'post', ['chatId' => $chatId, 'message' => $message]);

        $this->assertOk($response, 'sendMessage');
    }

    /**
     * Check whether the instance is authorised (useful for health-checks).
     *
     * @return array<string, mixed>
     */
    public function getStateInstance(): array
    {
        $response = $this->send('getStateInstance', 'get');

        $this->assertOk($response, 'getStateInstance');

        return $response->json() ?? [];
    }

    // -------------------------------------------------------------------------
    // Internal
    // -------------------------------------------------------------------------

    private function guard(): \App\Integrations\Security\EndpointGuard
    {
        return app(\App\Integrations\Security\EndpointGuard::class);
    }

    /** A pending request for one API method URL; the destination is validated by the SSRF guard first. */
    private function request(): PendingRequest
    {
        return Http::timeout($this->timeout)
            ->acceptJson()
            ->withHeaders(['Content-Type' => 'application/json']);
    }

    /** @throws \RuntimeException with a message that cannot contain the token (it is part of the URL) */
    private function send(string $method, string $httpMethod, array $body = []): Response
    {
        $url = $this->endpoint($method);
        try {
            $pending = $this->guard()->client($url, \App\Integrations\Providers\GreenApiProvider::HOSTS)
                ->timeout($this->timeout)->acceptJson();

            return $httpMethod === 'get' ? $pending->get($url) : $pending->post($url, $body);
        } catch (\App\Integrations\Exceptions\IntegrationException $e) {
            throw new \RuntimeException("GreenApiClient: {$method} blocked ({$e->reason})");
        } catch (\Throwable $e) {
            // the exception text contains the request URL, and the URL contains the API token
            throw new \RuntimeException("GreenApiClient: {$method} could not be completed (".class_basename($e).')');
        }
    }

    /**
     * Build an endpoint URL.
     *
     * Pattern: {apiUrl}/waInstance{idInstance}/{method}/{apiToken}
     */
    private function endpoint(string $method): string
    {
        if (! $this->idInstance || ! $this->apiToken) {
            // This path is only reached when tests forget to Http::fake(); it
            // also surfaces a clear error message during local misconfiguration.
            throw new \RuntimeException(
                'GreenApiClient: idInstance and apiToken are not configured. '
                . 'Set GREEN_API_ID_INSTANCE and GREEN_API_TOKEN in your .env file.'
            );
        }

        return "{$this->apiUrl}/waInstance{$this->idInstance}/{$method}/{$this->apiToken}";
    }

    private function assertOk(Response $response, string $method): void
    {
        if (! $response->successful()) {
            Log::warning('GreenApiClient: non-2xx response', [
                'method' => $method,
                'status' => $response->status(),
                // Never log the full body — it may contain message content (PII)
                'error'  => $response->json('error') ?? $response->json('message') ?? '(no body)',
            ]);

            throw new \RuntimeException(
                "GreenApiClient: {$method} failed with HTTP {$response->status()}"
            );
        }
    }

    // -------------------------------------------------------------------------
    // Credentials check (for admin health endpoint)
    // -------------------------------------------------------------------------

    /**
     * Returns true if credentials are present in config (not validated against API).
     */
    public function hasCredentials(): bool
    {
        return $this->idInstance !== '' && $this->apiToken !== '';
    }
}
