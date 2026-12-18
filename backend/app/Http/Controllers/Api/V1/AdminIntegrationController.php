<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Integrations\Exceptions\IntegrationException;
use App\Integrations\Registry\IntegrationRegistry;
use App\Integrations\Services\IntegrationAccess;
use App\Integrations\Services\IntegrationHealthService;
use App\Integrations\Services\IntegrationManager;
use App\Integrations\Services\IntegrationSettingsService;
use App\Models\IntegrationAuditLog;
use App\Models\IntegrationError;
use App\Models\IntegrationTestResult;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Admin > Settings > Integrations. Every action is authorized HERE (not only by the route group and not by
 * the front end): a dedicated integrations.* permission, and, for anything that changes a credential or
 * the active configuration, a recent password confirmation. Responses never contain a secret and are marked
 * no-store.
 */
class AdminIntegrationController extends Controller
{
    public function __construct(
        private readonly IntegrationRegistry $registry,
        private readonly IntegrationManager $manager,
        private readonly IntegrationAccess $access,
        private readonly IntegrationHealthService $health,
        private readonly IntegrationSettingsService $settings,
    ) {
    }

    /** Registered integrations (metadata only) + what the current admin may do. */
    public function index(Request $request): JsonResponse
    {
        $this->authorizeAction($request, 'integrations.view');

        $items = [];
        foreach ($this->registry->all() as $key => $provider) {
            $summary = $this->health->summary($key);
            $effective = app(\App\Integrations\Services\IntegrationSettingsService::class)->effective($key);
            $items[] = [...$this->manager->publicMeta($provider), 'health' => $summary, 'enabled' => $summary['enabled'], 'status_detail' => $this->manager->statusDetail($provider, $effective)];
        }

        return $this->respond([
            'data' => $items,
            'permissions' => $this->access->permissionsFor($request->user()),
            'reauthenticated' => $this->access->isRecent($request->user(), $request->user()->currentAccessToken()?->id),
            'encryption_available' => app(\App\Integrations\Security\SecretCipher::class)->isAvailable(),
            'environment' => $this->settings->environment(),
            'categories' => array_values(array_unique(array_map(fn ($i) => $i['category'], $items))),
        ]);
    }

    public function show(Request $request, string $key): JsonResponse
    {
        $this->authorizeAction($request, 'integrations.view');
        $this->registry->get($key);

        return $this->respond(['data' => $this->manager->describe($key), 'permissions' => $this->access->permissionsFor($request->user())]);
    }

    public function overview(Request $request): JsonResponse
    {
        $this->authorizeAction($request, 'integrations.view');

        return $this->respond(['data' => $this->health->overview()]);
    }

    public function versions(Request $request, string $key): JsonResponse
    {
        $this->authorizeAction($request, 'integrations.view');
        $this->registry->get($key);

        return $this->respond(['data' => $this->manager->versions($key)]);
    }

    public function errors(Request $request, string $key): JsonResponse
    {
        $this->authorizeAction($request, 'integrations.view');
        $this->registry->get($key);
        $rows = IntegrationError::where('integration_key', $key)->where('environment', $this->settings->environment())
            ->orderByDesc('last_seen_at')->limit(50)->get()->map(fn ($e) => [
                'operation' => $e->operation, 'category' => $e->category, 'message' => $e->message, 'occurrences' => $e->occurrences,
                'last_seen_at' => $e->last_seen_at?->toIso8601String(), 'first_seen_at' => $e->first_seen_at?->toIso8601String(),
                'reference' => $e->reference, 'config_version' => $e->config_version,
                'resolution' => \App\Integrations\DTOs\ErrorCategory::RESOLUTION[$e->category] ?? null,
            ]);

        return $this->respond(['data' => $rows]);
    }

    public function tests(Request $request, string $key): JsonResponse
    {
        $this->authorizeAction($request, 'integrations.view');
        $this->registry->get($key);
        $rows = IntegrationTestResult::where('integration_key', $key)->where('environment', $this->settings->environment())
            ->orderByDesc('created_at')->limit(30)->get()->map(fn ($t) => [
                'status' => $t->status, 'config_version' => $t->config_version, 'latency_ms' => $t->latency_ms,
                'trigger' => $t->trigger, 'created_at' => $t->created_at?->toIso8601String(), 'checks' => $t->checks,
            ]);

        return $this->respond(['data' => $rows]);
    }

    public function audit(Request $request): JsonResponse
    {
        $this->authorizeAction($request, 'integrations.audit');
        $filters = $request->validate([
            'integration' => ['nullable', 'string', 'max:64'], 'admin' => ['nullable', 'string', 'max:190'],
            'action' => ['nullable', 'string', 'max:48'], 'status' => ['nullable', 'in:success,failed'],
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);

        $query = IntegrationAuditLog::query()->orderByDesc('id');
        if (! empty($filters['integration'])) {
            $query->where('integration_key', $filters['integration']);
        }
        if (! empty($filters['admin'])) {
            $query->where('admin_email', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $filters['admin']).'%');
        }
        if (! empty($filters['action'])) {
            $query->where('action', $filters['action']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['from'])) {
            $query->where('created_at', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->where('created_at', '<=', $filters['to'].' 23:59:59');
        }
        $page = $query->paginate((int) ($filters['per_page'] ?? 25));

        return $this->respond([
            'data' => collect($page->items())->map(fn ($a) => [
                'id' => $a->id, 'integration' => $a->integration_key, 'admin' => $a->admin_email, 'action' => $a->action,
                'status' => $a->status, 'changed_fields' => $a->changed_fields, 'config_version' => $a->config_version,
                'detail' => $a->detail, 'created_at' => $a->created_at?->toIso8601String(),
            ]),
            'total' => $page->total(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage(),
        ]);
    }

    /** Confirm the admin's password for a short window (required before credential-changing actions). */
    public function reauth(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($this->access->permissionsFor($user) === []) {
            abort(403, 'You do not have access to Integration Management.');
        }
        $data = $request->validate(['password' => ['required', 'string', 'max:255']]);

        $limiter = 'integrations:reauth:'.$user->id;
        if (RateLimiter::tooManyAttempts($limiter, 5)) {
            return $this->respond(['message' => 'Too many attempts. Try again later.'], 429);
        }
        if (! $this->access->confirm($user, $data['password'], $user->currentAccessToken()?->id)) {
            RateLimiter::hit($limiter, 300);

            return $this->respond(['message' => 'The password is not correct.'], 422);
        }
        RateLimiter::clear($limiter);

        return $this->respond(['message' => 'Confirmed', 'valid_for_seconds' => (int) config('integrations.reauth_ttl', 600)]);
    }

    /** Copy a shared secret (only fields the guide declares) for pasting into the provider console: re-auth + audit. */
    public function revealSecret(Request $request, string $key, string $field): JsonResponse
    {
        $this->authorizeAction($request, 'integrations.configure', true);
        $this->registry->get($key);
        $limiter = 'integrations:reveal:'.$request->user()->id;
        if (RateLimiter::tooManyAttempts($limiter, 10)) {
            return $this->respond(['message' => 'Too many requests. Try again in a minute.'], 429);
        }
        RateLimiter::hit($limiter, 60);

        try {
            $value = $this->manager->revealSecret($key, $field, $request->user());
        } catch (IntegrationException $e) {
            return $this->fail($e);
        }

        return $this->respond(['value' => $value]);
    }

    /** Generate a secure random shared secret as a pending version; it is shown once for copying. */
    public function generateSecret(Request $request, string $key, string $field): JsonResponse
    {
        $this->authorizeAction($request, 'integrations.configure', true);
        $this->registry->get($key);

        try {
            $result = $this->manager->generateSecret($key, $field, $request->user());
        } catch (IntegrationException $e) {
            return $this->fail($e);
        }

        return $this->respond(['value' => $result['value'], 'version' => $result['version'], 'data' => $this->manager->describe($key)], 201);
    }

    public function savePending(Request $request, string $key): JsonResponse
    {
        $this->authorizeAction($request, 'integrations.configure', true);
        $this->registry->get($key);
        $data = $request->validate([
            'fields' => ['present', 'array'],
            'clear' => ['nullable', 'array', 'max:20'], 'clear.*' => ['string', 'max:64'],
            'confirm_clear' => ['nullable', 'boolean'],
            'lock_version' => ['nullable', 'integer', 'min:0'],
        ]);

        try {
            $version = $this->manager->savePending($key, $data['fields'], $data['clear'] ?? [], (bool) ($data['confirm_clear'] ?? false), $data['lock_version'] ?? null, $request->user());
        } catch (IntegrationException $e) {
            return $this->fail($e);
        }

        return $this->respond(['data' => $this->manager->describe($key), 'version' => $version->version], 201);
    }

    public function test(Request $request, string $key): JsonResponse
    {
        $this->authorizeAction($request, 'integrations.test');
        $this->registry->get($key);
        $data = $request->validate(['target' => ['required', 'in:active,pending'], 'send_test_email' => ['nullable', 'boolean']]);

        $limit = (int) config('integrations.test_rate_limit', 6);
        $limiter = 'integrations:test:'.$request->user()->id.':'.$key;
        if (RateLimiter::tooManyAttempts($limiter, $limit)) {
            return $this->respond(['message' => 'Too many connection tests. Wait a minute and try again.', 'retry_after' => RateLimiter::availableIn($limiter)], 429);
        }
        RateLimiter::hit($limiter, 60);

        // Only the requesting admin's own address can receive a test email.
        $recipient = ($data['send_test_email'] ?? false) ? $request->user()->email : null;

        try {
            $result = $this->manager->test($key, $data['target'], $request->user(), $recipient);
        } catch (IntegrationException $e) {
            return $this->fail($e);
        }

        return $this->respond(['data' => $result, 'health' => $this->health->summary($key)]);
    }

    /** Admin functional testing center: runs one REAL test (e-mail, model prompt, object round trip ...) on the active or pending configuration. */
    public function functional(Request $request, string $key, string $test): JsonResponse
    {
        $this->authorizeAction($request, 'integrations.test');
        $this->registry->get($key);
        $data = $request->validate(['target' => ['required', 'in:active,pending'], 'input' => ['nullable', 'array', 'max:10']]);

        try {
            $result = app(\App\Integrations\Services\FunctionalTestRunner::class)->run($key, $test, $data['target'], (array) ($data['input'] ?? []), $request->user());
        } catch (IntegrationException $e) {
            return $this->fail($e);
        }

        return $this->respond(['data' => $result, 'health' => $this->health->summary($key), 'status_detail' => $this->manager->describe($key)['status_detail']]);
    }

    public function activate(Request $request, string $key): JsonResponse
    {
        $this->authorizeAction($request, 'integrations.activate', true);
        $this->registry->get($key);
        $data = $request->validate(['version_id' => ['required', 'integer'], 'approve_untested' => ['nullable', 'boolean'], 'lock_version' => ['nullable', 'integer', 'min:0']]);

        try {
            $result = $this->manager->activate($key, (int) $data['version_id'], (bool) ($data['approve_untested'] ?? false), $data['lock_version'] ?? null, $request->user());
        } catch (IntegrationException $e) {
            return $this->fail($e);
        }

        return $this->respond(['data' => $this->manager->describe($key), 'required_actions' => $result['required_actions']]);
    }

    public function enable(Request $request, string $key): JsonResponse
    {
        return $this->switchState($request, $key, true);
    }

    public function disable(Request $request, string $key): JsonResponse
    {
        return $this->switchState($request, $key, false);
    }

    public function rollback(Request $request, string $key): JsonResponse
    {
        $this->authorizeAction($request, 'integrations.rollback', true);
        $this->registry->get($key);
        $data = $request->validate(['version_id' => ['required', 'integer'], 'lock_version' => ['nullable', 'integer', 'min:0']]);

        try {
            $this->manager->rollback($key, (int) $data['version_id'], $data['lock_version'] ?? null, $request->user());
        } catch (IntegrationException $e) {
            return $this->fail($e);
        }

        return $this->respond(['data' => $this->manager->describe($key)]);
    }

    public function revoke(Request $request, string $key): JsonResponse
    {
        $this->authorizeAction($request, 'integrations.rollback', true);
        $this->registry->get($key);
        $data = $request->validate(['version_id' => ['required', 'integer']]);

        try {
            $this->manager->revoke($key, (int) $data['version_id'], $request->user());
        } catch (IntegrationException $e) {
            return $this->fail($e);
        }

        return $this->respond(['data' => $this->manager->describe($key)]);
    }

    private function switchState(Request $request, string $key, bool $enabled): JsonResponse
    {
        $this->authorizeAction($request, $enabled ? 'integrations.activate' : 'integrations.disable', true);
        $this->registry->get($key);
        $data = $request->validate(['lock_version' => ['nullable', 'integer', 'min:0']]);

        try {
            $this->manager->setEnabled($key, $enabled, $data['lock_version'] ?? null, $request->user());
        } catch (IntegrationException $e) {
            return $this->fail($e);
        }

        return $this->respond(['data' => $this->manager->describe($key)]);
    }

    /** Backend authorization: role, permission and (optionally) a recent password confirmation. */
    private function authorizeAction(Request $request, string $permission, bool $needsReauth = false): void
    {
        $user = $request->user();
        if (! $this->access->can($user, $permission)) {
            abort(403, 'You do not have permission to do this.');
        }
        if ($needsReauth && ! $this->access->isRecent($user, $user->currentAccessToken()?->id)) {
            abort(response()->json(['message' => 'Confirm your password to continue.', 'code' => 'REAUTH_REQUIRED'], 428)->header('Cache-Control', 'no-store, private'));
        }
    }

    private function fail(IntegrationException $e): JsonResponse
    {
        return $this->respond(['message' => $e->getMessage(), 'code' => strtoupper($e->reason)], $e->status);
    }

    /** @param array<string, mixed> $payload */
    private function respond(array $payload, int $status = 200): JsonResponse
    {
        $lang = \App\Integrations\Guide\MessageCatalog::normalize(request()->header('X-Talimi-Lang'));
        $payload = \App\Integrations\Guide\MessageCatalog::tree($payload, $lang);

        return response()->json($payload, $status)->header('Cache-Control', 'no-store, private')->header('Pragma', 'no-cache');
    }
}
