<?php

declare(strict_types=1);

use Grazulex\ApiIdempotency\Drivers\DatabaseDriver;
use Grazulex\ApiIdempotency\Events\IdempotentPayloadMismatch;
use Grazulex\ApiIdempotency\Events\IdempotentRequestReplayed;
use Grazulex\ApiIdempotency\Exceptions\PayloadMismatchException;
use Grazulex\ApiIdempotency\Http\Middleware\IdempotentMiddleware;
use Grazulex\ApiIdempotency\IdempotencyManager;
use Grazulex\ApiIdempotency\Support\IdempotencyRecord;
use Grazulex\ApiIdempotency\Support\PayloadFingerprint;
use Grazulex\ApiIdempotency\Tests\Support\CompletingDriver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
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
        'api-idempotency.scope.enabled' => false,
        'api-idempotency.logging.enabled' => false,
        'api-idempotency.conflict.strategy' => 'wait',
        'api-idempotency.conflict.retry_interval' => 1,
    ]);

    $this->db = new DatabaseDriver(app('db'), ['connection' => 'testing', 'table' => 'idempotency_keys'], 3600);
    $original = Request::create('/api/orders', 'POST', ['amount' => 100]);

    // Request A holds the lock, and completes while request B waits for it
    $driver = new CompletingDriver($this->db, 2, function ($inner, string $key, ?string $scope) use ($original) {
        $now = new DateTimeImmutable;
        $inner->store($key, new IdempotencyRecord(
            $key, $scope, PayloadFingerprint::generate($original), 'POST', 'api/orders', 201,
            ['content-type' => ['application/json']], '{"order":"A"}', 13, 'completed',
            $now, $now->modify('+1 hour'),
        ), $scope);
    });

    app()->instance(IdempotencyManager::class, new IdempotencyManager($driver, config('api-idempotency')));
    $this->db->lock('shared-key-000001', null, 10);
});

function waitingRequest(array $body): Request
{
    $request = Request::create('/api/orders', 'POST', $body);
    $request->headers->set('Idempotency-Key', 'shared-key-000001');

    return $request;
}

it('rejects a waiting request whose payload differs from the completed one', function () {
    Event::fake([IdempotentPayloadMismatch::class]);
    $ran = false;

    expect(fn () => app(IdempotentMiddleware::class)->handle(waitingRequest(['amount' => 999999]), function () use (&$ran) {
        $ran = true;

        return new JsonResponse(['order' => 'B'], 201);
    }))->toThrow(PayloadMismatchException::class);

    expect($ran)->toBeFalse();
    Event::assertDispatched(IdempotentPayloadMismatch::class);
});

it('replays the completed response to a waiting request with the same payload', function () {
    Event::fake([IdempotentRequestReplayed::class]);

    $response = app(IdempotentMiddleware::class)->handle(
        waitingRequest(['amount' => 100]),
        fn () => new JsonResponse(['order' => 'B'], 201),
    );

    expect($response->getStatusCode())->toBe(201)
        ->and($response->getContent())->toBe('{"order":"A"}')
        ->and($response->headers->get('X-Idempotent-Replayed'))->toBe('true');
    Event::assertDispatched(IdempotentRequestReplayed::class);
});
