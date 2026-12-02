<?php

declare(strict_types=1);

use Grazulex\ApiIdempotency\Http\Middleware\IdempotentMiddleware;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Contracts\Routing\UrlRoutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    config([
        'api-idempotency.scope.enabled' => true,
        'api-idempotency.scope.resolver' => 'user',
        'api-idempotency.logging.enabled' => false,
        'auth.guards.token' => ['driver' => 'order-test-token'],
    ]);

    Auth::viaRequest('order-test-token', fn (Request $request) => match ($request->bearerToken()) {
        'token-12' => new GenericUser(['id' => 12, 'team_id' => 3]),
        'token-7' => new GenericUser(['id' => 7, 'team_id' => 3]),
        default => null,
    });

    Route::post('/api/payments', fn (Request $request) => new JsonResponse([
        'owner' => $request->user()->getAuthIdentifier(),
    ], 201))->middleware(['idempotent', 'auth:token']);
});

/**
 * Each HTTP request of a real application starts with a fresh auth manager.
 */
function freshAuth(): void
{
    config(['auth.defaults.guard' => 'web']);
    Auth::forgetGuards();
}

it('runs the idempotent middleware after authentication whatever the route order', function () {
    app(HttpKernel::class);
    $route = app(Router::class)->getRoutes()->match(Request::create('/api/payments', 'POST'));
    $middleware = app(Router::class)->gatherRouteMiddleware($route);

    expect(array_search(IdempotentMiddleware::class, $middleware, true))
        ->toBeGreaterThan(array_search('Illuminate\Auth\Middleware\Authenticate:token', $middleware, true));
});

it('keeps the priority once the HTTP kernel is resolved', function () {
    app(HttpKernel::class);

    expect(app(Router::class)->middlewarePriority)->toContain(IdempotentMiddleware::class);
});

it('does not replay a stored response to an unauthenticated request', function () {
    $this->postJson('/api/payments', ['amount' => 10], ['Idempotency-Key' => 'victim-key-123456', 'Authorization' => 'Bearer token-12'])
        ->assertStatus(201)
        ->assertHeader('X-Idempotent-Replayed', 'false');

    freshAuth();

    $this->postJson('/api/payments', ['amount' => 10], ['Idempotency-Key' => 'victim-key-123456'])
        ->assertStatus(401);
});

it('scopes the key to the authenticated user when listed before auth', function () {
    $this->postJson('/api/payments', ['amount' => 10], ['Idempotency-Key' => 'victim-key-123456', 'Authorization' => 'Bearer token-12'])
        ->assertStatus(201);

    freshAuth();

    $this->postJson('/api/payments', ['amount' => 10], ['Idempotency-Key' => 'victim-key-123456', 'Authorization' => 'Bearer token-7'])
        ->assertStatus(201)
        ->assertHeader('X-Idempotent-Replayed', 'false')
        ->assertJson(['owner' => 7]);

    freshAuth();

    $this->postJson('/api/payments', ['amount' => 10], ['Idempotency-Key' => 'victim-key-123456', 'Authorization' => 'Bearer token-12'])
        ->assertHeader('X-Idempotent-Replayed', 'true')
        ->assertJson(['owner' => 12]);
});

it('accepts an integer tenant id as scope', function () {
    config(['api-idempotency.scope.resolver' => 'tenant']);

    Route::post('/api/tenant-orders', fn (Request $request) => new JsonResponse([
        'owner' => $request->user()->getAuthIdentifier(),
    ], 201))->middleware(['auth:token', 'idempotent']);

    $this->postJson('/api/tenant-orders', [], ['Idempotency-Key' => 'tenant-key-000001', 'Authorization' => 'Bearer token-12'])
        ->assertStatus(201)
        ->assertHeader('X-Idempotent-Replayed', 'false');

    freshAuth();

    // Same team: the team shares the key
    $this->postJson('/api/tenant-orders', [], ['Idempotency-Key' => 'tenant-key-000001', 'Authorization' => 'Bearer token-7'])
        ->assertHeader('X-Idempotent-Replayed', 'true')
        ->assertJson(['owner' => 12]);
});

it('accepts a bound route model as custom scope', function () {
    Route::bind('team', fn (string $value) => new class($value) implements UrlRoutable
    {
        public function __construct(public string $slug) {}

        public function getRouteKey(): mixed
        {
            return $this->slug;
        }

        public function getRouteKeyName(): string
        {
            return 'slug';
        }

        public function resolveRouteBinding($value, $field = null): ?self
        {
            return null;
        }

        public function resolveChildRouteBinding($childType, $value, $field): ?self
        {
            return null;
        }
    });

    Route::post('/api/teams/{team}/orders', fn () => new JsonResponse(['order' => uniqid()], 201))
        ->middleware(['idempotent:scope=team', SubstituteBindings::class]);

    $first = $this->postJson('/api/teams/acme/orders', [], ['Idempotency-Key' => 'team-key-0000001'])
        ->assertStatus(201)
        ->assertHeader('X-Idempotent-Replayed', 'false');

    $this->postJson('/api/teams/acme/orders', [], ['Idempotency-Key' => 'team-key-0000001'])
        ->assertHeader('X-Idempotent-Replayed', 'true')
        ->assertJson($first->json());

    $this->postJson('/api/teams/other/orders', [], ['Idempotency-Key' => 'team-key-0000001'])
        ->assertHeader('X-Idempotent-Replayed', 'false');
});

it('rejects a scope that cannot be turned into a string', function () {
    config(['api-idempotency.scope.resolver' => fn () => ['not', 'a', 'scope']]);

    $request = Request::create('/api/orders', 'POST');
    $request->headers->set('Idempotency-Key', 'array-scope-00001');

    app(IdempotentMiddleware::class)->handle($request, fn () => new JsonResponse([], 201));
})->throws(UnexpectedValueException::class);
