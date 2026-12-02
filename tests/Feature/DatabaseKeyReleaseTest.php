<?php

declare(strict_types=1);

use Grazulex\ApiIdempotency\Drivers\DatabaseDriver;
use Grazulex\ApiIdempotency\Exceptions\ConflictException;
use Grazulex\ApiIdempotency\Http\Middleware\IdempotentMiddleware;
use Grazulex\ApiIdempotency\IdempotencyManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    Schema::create('idempotency_keys', function ($table) {
        $table->id();
        $table->string('key', 255);
        $table->string('scope')->nullable();
        $table->string('fingerprint', 64)->nullable();
        $table->string('method', 10);
        $table->string('path', 500);
        $table->unsignedSmallInteger('status_code');
        $table->json('response_headers')->nullable();
        $table->longText('response_body')->nullable();
        $table->unsignedInteger('response_size')->default(0);
        $table->string('state', 20)->default('processing');
        $table->timestamp('locked_until')->nullable();
        $table->timestamp('created_at');
        $table->timestamp('expires_at');
        $table->unique(['key', 'scope']);
    });

    config([
        'api-idempotency.driver' => 'database',
        'api-idempotency.scope.enabled' => false,
        'api-idempotency.logging.enabled' => false,
        'api-idempotency.conflict.wait_timeout' => 1,
        'api-idempotency.conflict.retry_interval' => 20,
    ]);

    $this->db = new DatabaseDriver(app('db'), ['connection' => 'testing', 'table' => 'idempotency_keys'], 3600);
    app()->instance(IdempotencyManager::class, new IdempotencyManager($this->db, config('api-idempotency')));
});

function releaseRequest(string $key = 'retry-me-0000001'): Request
{
    $request = Request::create('/api/orders', 'POST', ['amount' => 10]);
    $request->headers->set('Idempotency-Key', $key);

    return $request;
}

it('lets the client retry with the same key after a response that is not stored', function (Closure $firstAttempt) {
    $runs = 0;

    try {
        app(IdempotentMiddleware::class)->handle(releaseRequest(), function () use (&$runs, $firstAttempt) {
            $runs++;

            return $firstAttempt();
        });
    } catch (RuntimeException) {
        // the first attempt failed
    }

    expect(DB::table('idempotency_keys')->count())->toBe(0);

    $response = app(IdempotentMiddleware::class)->handle(releaseRequest(), function () use (&$runs) {
        $runs++;

        return new JsonResponse(['order' => 'created'], 201);
    });

    expect($runs)->toBe(2)
        ->and($response->getStatusCode())->toBe(201)
        ->and(app(IdempotentMiddleware::class)->handle(releaseRequest(), fn () => new JsonResponse([], 500))->getContent())
        ->toBe('{"order":"created"}');
})->with([
    'server error' => [fn () => new JsonResponse(['error' => 'gateway down'], 502)],
    'exception' => [fn () => throw new RuntimeException('boom')],
]);

it('takes over a processing record whose lock expired', function () {
    DB::table('idempotency_keys')->insert([
        'key' => 'abandoned-key-0001', 'scope' => null, 'method' => '', 'path' => '', 'status_code' => 0,
        'state' => 'processing', 'locked_until' => now()->subSecond(), 'created_at' => now()->subMinute(),
        'expires_at' => now()->addHour(),
    ]);

    $response = app(IdempotentMiddleware::class)->handle(
        releaseRequest('abandoned-key-0001'),
        fn () => new JsonResponse(['order' => 'created'], 201),
    );

    expect($response->getStatusCode())->toBe(201)
        ->and(DB::table('idempotency_keys')->where('key', 'abandoned-key-0001')->value('state'))->toBe('completed');
});

it('still answers 409 while the lock of a processing record is held', function () {
    $this->db->lock('busy-key-00000001', null, 30);

    app(IdempotentMiddleware::class)->handle(releaseRequest('busy-key-00000001'), fn () => new JsonResponse([], 201));
})->throws(ConflictException::class);

it('does not take the lock when a concurrent request inserted the row first', function () {
    $raced = false;

    DB::listen(function ($query) use (&$raced) {
        if (! $raced && str_contains($query->sql, 'exists')) {
            $raced = true;
            DB::table('idempotency_keys')->insert([
                'key' => 'race-key-0000001', 'scope' => 'user-1', 'method' => '', 'path' => '', 'status_code' => 0,
                'state' => 'processing', 'locked_until' => now()->addSeconds(10), 'created_at' => now(),
                'expires_at' => now()->addHour(),
            ]);
        }
    });

    expect($this->db->lock('race-key-0000001', 'user-1'))->toBeFalse();
});

it('keeps a completed record when it is unlocked', function () {
    app(IdempotentMiddleware::class)->handle(releaseRequest('completed-key-001'), fn () => new JsonResponse(['n' => 1], 201));

    $this->db->unlock('completed-key-001');

    expect(DB::table('idempotency_keys')->where('key', 'completed-key-001')->value('state'))->toBe('completed');
});
