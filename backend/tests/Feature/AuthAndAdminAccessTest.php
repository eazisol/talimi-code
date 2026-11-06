<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * AUD-P2-023: API guests always get a JSON 401, whatever their Accept header.
 * AUD-P2-025: every /admin route is guarded by the "admin" middleware at the
 * route level, on top of the controllers' own checks.
 */
class AuthAndAdminAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response(['ok' => true])]);

        // /auth/me reads currentPlan() without a null guard.
        Plan::create([
            'code' => 'free',
            'name' => 'Free',
            'price_cents' => 0,
            'interval' => 'monthly',
            'features' => ['uploads_per_month' => 3],
        ]);
    }

    private function makeUser(string $role = 'student'): User
    {
        return User::create([
            'name' => 'Test '.$role,
            'email' => $role.'-'.uniqid().'@example.com',
            'password' => bcrypt('password'),
            'role' => $role,
        ]);
    }

    /** Fresh request state so a session user never shadows the bearer token. */
    private function bearer(?string $token): self
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        // The global API throttle (60/min) would trip while sweeping every route.
        Cache::flush();

        $this->defaultHeaders = [];

        return $token === null ? $this : $this->withHeaders(['Authorization' => 'Bearer '.$token]);
    }

    /** A request with no Accept header at all, as curl or a browser would send. */
    private function rawRequest(string $method, string $uri, array $headers = []): TestResponse
    {
        $server = $this->transformHeadersToServerVars($headers);
        unset($server['HTTP_ACCEPT']);

        return $this->call($method, $uri, [], [], [], $server);
    }

    /** @return array<int, array{0: string, 1: string}> [method, uri] for every admin route */
    private function adminRoutes(): array
    {
        $routes = [];

        /** @var RouteDefinition $route */
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/admin')) {
                continue;
            }

            $uri = preg_replace_callback('/\{(\w+)\??\}/', fn ($m) => match ($m[1]) {
                'role' => 'student',
                default => '999999',
            }, $route->uri());

            foreach ($route->methods() as $method) {
                if (! in_array($method, ['HEAD', 'OPTIONS'], true)) {
                    $routes[] = [$method, '/'.$uri];
                }
            }
        }

        return $routes;
    }

    /* ------------------------------ AUD-P2-023 ------------------------------ */

    public function test_guests_without_accept_header_get_json_401_not_500(): void
    {
        foreach (['/api/v1/auth/me', '/api/v1/courses', '/api/v1/admin/stats', '/api/v1/admin/users'] as $uri) {
            $response = $this->rawRequest('GET', $uri);

            $this->assertSame(401, $response->getStatusCode(), "GET {$uri} returned {$response->getStatusCode()}");
            $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'), $uri);
            $response->assertExactJson(['message' => 'Unauthenticated.']);
        }

        $this->rawRequest('POST', '/api/v1/courses', ['Content-Type' => 'application/x-www-form-urlencoded'])
            ->assertStatus(401)
            ->assertExactJson(['message' => 'Unauthenticated.']);
    }

    public function test_guests_with_accept_json_get_401(): void
    {
        foreach (['/api/v1/auth/me', '/api/v1/courses', '/api/v1/admin/stats'] as $uri) {
            $this->getJson($uri)->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);
        }
    }

    public function test_an_invalid_bearer_token_gets_401(): void
    {
        $this->bearer('1|not-a-real-token')->getJson('/api/v1/auth/me')->assertUnauthorized();

        $this->rawRequest('GET', '/api/v1/courses', ['Authorization' => 'Bearer 1|not-a-real-token'])
            ->assertStatus(401)
            ->assertExactJson(['message' => 'Unauthenticated.']);
    }

    public function test_other_api_errors_render_json_without_accept_header(): void
    {
        // Unknown route → 404 JSON.
        $missing = $this->rawRequest('GET', '/api/v1/definitely-not-a-route');
        $missing->assertNotFound();
        $this->assertStringContainsString('application/json', (string) $missing->headers->get('Content-Type'));

        // Wrong verb → 405 JSON.
        $wrongVerb = $this->rawRequest('DELETE', '/api/v1/plans');
        $wrongVerb->assertStatus(405);
        $this->assertStringContainsString('application/json', (string) $wrongVerb->headers->get('Content-Type'));

        // Validation → 422 JSON, not a redirect back.
        $invalid = $this->rawRequest('POST', '/api/v1/auth/login', ['Content-Type' => 'application/x-www-form-urlencoded']);
        $invalid->assertStatus(422);
        $this->assertStringContainsString('application/json', (string) $invalid->headers->get('Content-Type'));
        $this->assertArrayHasKey('errors', $invalid->json());

        // Missing record behind auth → 404 JSON.
        $token = $this->makeUser()->createToken('auth_token')->plainTextToken;
        $this->bearer(null);
        $notFound = $this->rawRequest('GET', '/api/v1/courses/999999', ['Authorization' => 'Bearer '.$token]);
        $notFound->assertNotFound();
        $this->assertStringContainsString('application/json', (string) $notFound->headers->get('Content-Type'));
    }

    public function test_public_routes_stay_reachable_without_auth(): void
    {
        $this->getJson('/api/v1/plans')->assertOk();
        $this->postJson('/api/v1/auth/login', [])->assertStatus(422);
        $this->postJson('/api/v1/auth/register', [])->assertStatus(422);
        $this->postJson('/api/v1/auth/forgot-password', [])->assertStatus(422);

        // The webhook rejects the unsigned call itself — it is never a 401.
        $status = $this->postJson('/api/v1/public/webhooks/payments', [])->getStatusCode();
        $this->assertNotSame(401, $status);
        $this->assertNotSame(500, $status);
    }

    public function test_students_keep_token_access_to_their_own_endpoints(): void
    {
        $token = $this->makeUser()->createToken('auth_token')->plainTextToken;

        $this->bearer($token)->getJson('/api/v1/auth/me')->assertOk();
        $this->bearer($token)->getJson('/api/v1/courses')->assertOk();
        $this->bearer(null);
        $this->rawRequest('GET', '/api/v1/courses', ['Authorization' => 'Bearer '.$token])->assertOk();
    }

    /* ------------------------------ AUD-P2-025 ------------------------------ */

    public function test_the_admin_route_inventory_is_fully_guarded(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RouteDefinition $r) => str_starts_with($r->uri(), 'api/v1/admin'));

        $this->assertGreaterThanOrEqual(53, $routes->count());

        foreach ($routes as $route) {
            $middleware = $route->gatherMiddleware();
            $this->assertContains('auth:sanctum', $middleware, $route->uri());
            $this->assertContains('admin', $middleware, $route->uri());
        }
    }

    public function test_students_are_forbidden_on_every_admin_route(): void
    {
        $this->assertNonAdminForbiddenEverywhere('student');
    }

    public function test_mentors_are_forbidden_on_every_admin_route(): void
    {
        $this->assertNonAdminForbiddenEverywhere('mentor');
    }

    private function assertNonAdminForbiddenEverywhere(string $role): void
    {
        $token = $this->makeUser($role)->createToken('auth_token')->plainTextToken;
        $routes = $this->adminRoutes();
        $this->assertNotEmpty($routes);

        foreach ($routes as [$method, $uri]) {
            $response = $this->bearer($token)->json($method, $uri);
            $this->assertSame(403, $response->getStatusCode(), "{$role} {$method} {$uri} returned {$response->getStatusCode()}");
            $response->assertExactJson(['message' => 'Admin access required.']);
        }

        // Same answer without an Accept header.
        $this->bearer(null);
        $this->rawRequest('GET', '/api/v1/admin/stats', ['Authorization' => 'Bearer '.$token])
            ->assertStatus(403)
            ->assertExactJson(['message' => 'Admin access required.']);
    }

    public function test_admins_can_reach_admin_endpoints(): void
    {
        $token = $this->makeUser('admin')->createToken('auth_token')->plainTextToken;

        foreach (['/api/v1/admin/stats', '/api/v1/admin/users', '/api/v1/admin/colleges', '/api/v1/admin/blog', '/api/v1/admin/impersonation-logs'] as $uri) {
            $this->bearer($token)->getJson($uri)->assertOk();
        }

        // Past the middleware, the controller's own 404 is still reported.
        $this->bearer($token)->getJson('/api/v1/admin/summaries/999999')->assertNotFound();
    }

    public function test_an_impersonating_session_cannot_reach_admin_routes(): void
    {
        $adminToken = $this->makeUser('admin')->createToken('auth_token')->plainTextToken;
        $target = $this->makeUser();

        $token = $this->bearer($adminToken)
            ->postJson("/api/v1/admin/users/{$target->id}/impersonate")
            ->assertOk()
            ->json('token');

        $this->bearer($token)->getJson('/api/v1/admin/stats')
            ->assertForbidden()
            ->assertExactJson(['message' => 'Admin access required.']);

        // Stopping impersonation lives outside /admin and stays reachable.
        $this->bearer($token)->postJson('/api/v1/auth/stop-impersonating')->assertOk();
    }
}
