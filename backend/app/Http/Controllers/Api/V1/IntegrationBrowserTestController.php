<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\IntegrationReverbTest;
use App\Http\Controllers\Controller;
use App\Integrations\DTOs\ErrorCategory;
use App\Integrations\DTOs\HealthStatus;
use App\Integrations\DTOs\TestResult;
use App\Integrations\Services\FunctionalTestRunner;
use App\Integrations\Services\IntegrationAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Functional tests that need the administrator's BROWSER: the Reverb WebSocket delivery test and the Google
 * authorization test. The server decides what counts as success (a one-time nonce delivered through the socket, a
 * real consent result); the browser can never simply claim it worked.
 */
class IntegrationBrowserTestController extends Controller
{
    public function __construct(private readonly IntegrationAccess $access, private readonly FunctionalTestRunner $runner)
    {
    }

    private function authorizeTest(Request $request): void
    {
        abort_unless($this->access->can($request->user(), 'integrations.test'), 403, 'You do not have permission to do this.');
    }

    private function limited(Request $request, string $name, int $attempts): ?JsonResponse
    {
        $bucket = 'integrations:browser:'.$name.':'.$request->user()->id;
        if (RateLimiter::tooManyAttempts($bucket, $attempts)) {
            return response()->json(['message' => 'Too many tests. Try again in a few minutes.', 'code' => 'RATE_LIMITED'], 429);
        }
        RateLimiter::hit($bucket, 600);

        return null;
    }

    // ------------------------------------------------------------------ Reverb

    /** Step 1: publish the isolated event. The nonce is NOT returned: the browser can only learn it through the socket. */
    public function reverbStart(Request $request): JsonResponse
    {
        $this->authorizeTest($request);
        if ($limited = $this->limited($request, 'reverb', 10)) {
            return $limited;
        }
        $nonce = Str::random(24);
        Cache::put('integrations:reverb-test:'.$request->user()->id, ['nonce' => $nonce, 'at' => microtime(true)], 60);
        try {
            broadcast(new IntegrationReverbTest($request->user()->id, $nonce));
        } catch (\Throwable $e) {
            Cache::forget('integrations:reverb-test:'.$request->user()->id);
            $result = TestResult::make(HealthStatus::NETWORK_ERROR, [TestResult::check('websocket', 'failed', 'The server could not publish to Reverb: is the Reverb server running?')], null, ErrorCategory::NETWORK_ERROR, 'The server could not publish to Reverb.');
            $this->runner->recordBrowserResult('reverb', 'func:ws', 'websocket', $result, $request->user(), false);

            return response()->json(['published' => false, 'message' => 'The server could not publish to Reverb.'], 502);
        }

        return response()->json(['published' => true]);
    }

    /** Step 2: the browser reports what it received. Success needs the exact nonce AND a real WebSocket transport. */
    public function reverbReport(Request $request): JsonResponse
    {
        $this->authorizeTest($request);
        $data = $request->validate(['nonce' => ['nullable', 'string', 'max:64'], 'transport' => ['nullable', 'string', 'max:24'], 'error' => ['nullable', 'string', 'max:40']]);
        $pending = Cache::pull('integrations:reverb-test:'.$request->user()->id);

        $checks = [];
        $ok = false;
        if (! $pending) {
            $checks[] = TestResult::check('websocket', 'failed', 'No test was started or it expired. Start the test again.');
        } elseif (empty($data['nonce'])) {
            $checks[] = TestResult::check('websocket', 'failed', 'The browser did not receive the event through the WebSocket in time ('.($data['error'] ?? 'timeout').'). Check the public WebSocket host, TLS and the web build key.');
        } elseif (! hash_equals($pending['nonce'], (string) $data['nonce'])) {
            $checks[] = TestResult::check('websocket', 'failed', 'The received event did not match the one that was published.');
        } elseif (! in_array(strtolower((string) ($data['transport'] ?? '')), ['ws', 'wss', 'websocket'], true)) {
            $checks[] = TestResult::check('websocket', 'failed', 'The event arrived over a fallback transport, not a WebSocket: a polling fallback does not count.');
        } else {
            $ms = (int) round((microtime(true) - $pending['at']) * 1000);
            $checks[] = TestResult::check('websocket', 'ok', 'The event was delivered through an authenticated WebSocket in '.$ms.' ms.');
            $ok = true;
        }
        $result = TestResult::make($ok ? HealthStatus::CONNECTED : HealthStatus::NETWORK_ERROR, $checks, $ok ? $ms : null, $ok ? null : ErrorCategory::NETWORK_ERROR, $ok ? null : 'The WebSocket test failed.');
        $evidence = $this->runner->recordBrowserResult('reverb', 'func:ws', 'websocket', $result, $request->user(), $ok);

        return response()->json(['data' => ['status' => $result->status, 'checks' => $result->checks, 'latency_ms' => $result->latencyMs, 'message' => $result->message, 'evidence_recorded' => $evidence, 'test' => 'websocket', 'target' => 'active', 'tested_at' => now()->toIso8601String()]]);
    }

    // ------------------------------------------------------------------ Google OAuth

    public function googleStart(Request $request): JsonResponse
    {
        $this->authorizeTest($request);
        if ($limited = $this->limited($request, 'google', 6)) {
            return $limited;
        }
        if (! app(\App\Integrations\Services\IntegrationSettingsService::class)->isConfigured('google_oauth')) {
            return response()->json(['message' => 'The shared Google OAuth client is not configured.', 'code' => 'NOT_CONFIGURED'], 422);
        }

        return response()->json(['authorization_url' => app(GoogleAuthController::class)->diagnosticUrl($request->user()->id)]);
    }

    /** Reads (once) the outcome the OAuth callback parked for this administrator and records it. */
    public function googleResult(Request $request): JsonResponse
    {
        $this->authorizeTest($request);
        $outcome = Cache::pull('google:diag:'.$request->user()->id);
        $checks = [];
        $ok = false;
        if (! $outcome) {
            $checks[] = TestResult::check('authorization', 'failed', 'No authorization result was received. Start the test again.');
        } elseif (! ($outcome['ok'] ?? false)) {
            $checks[] = TestResult::check('authorization', 'failed', (string) ($outcome['message'] ?? 'Google did not grant access.'));
        } else {
            $scopes = array_map(fn ($s) => str_replace('https://www.googleapis.com/auth/', '', (string) $s), (array) ($outcome['scopes'] ?? []));
            $missing = array_diff(['openid', 'userinfo.email', 'userinfo.profile'], array_map(fn ($s) => $s === 'email' ? 'userinfo.email' : ($s === 'profile' ? 'userinfo.profile' : $s), $scopes));
            $checks[] = TestResult::check('authorization', 'ok', 'Google authorized a test sign-in for an account at '.($outcome['domain'] ?? 'an unknown domain').'. No account was linked and no token was stored.');
            $checks[] = TestResult::check('scopes', $missing ? 'warning' : 'ok', $missing ? 'Some sign-in scopes were not granted: '.implode(', ', $missing).'.' : 'The sign-in scopes (openid, email, profile) were granted.');
            $ok = true;
        }
        $result = TestResult::make($ok ? HealthStatus::CONNECTED : HealthStatus::INVALID_CREDENTIALS, $checks, null, $ok ? null : ErrorCategory::AUTHENTICATION_FAILED, $ok ? null : 'The Google authorization test failed.');
        $evidence = $this->runner->recordBrowserResult('google_oauth', 'func:oauth', 'authorization', $result, $request->user(), $ok);

        return response()->json(['data' => ['status' => $result->status, 'checks' => $result->checks, 'message' => $result->message, 'evidence_recorded' => $evidence, 'test' => 'authorization', 'target' => 'active', 'tested_at' => now()->toIso8601String()]]);
    }
}
