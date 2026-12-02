<?php

declare(strict_types=1);

use Grazulex\ApiIdempotency\Exceptions\ConflictException;
use Grazulex\ApiIdempotency\Http\Middleware\IdempotentMiddleware;
use Grazulex\ApiIdempotency\IdempotencyManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

beforeEach(function () {
    config([
        'api-idempotency.scope.enabled' => false,
        'api-idempotency.logging.enabled' => false,
    ]);
});

function slowRequest(): Request
{
    $request = Request::create('/api/payments', 'POST', ['amount' => 10]);
    $request->headers->set('Idempotency-Key', 'slow-request-00001');

    return $request;
}

/**
 * Runs a request that takes $seconds, during which the client retries.
 *
 * @return array{runs: int, retry: Throwable|null}
 */
function retryDuringSlowRequest(int $seconds): array
{
    $runs = 0;
    $retry = null;
    $test = test();

    $handler = function () use (&$runs, &$retry, &$handler, $seconds, $test) {
        $runs++;

        if ($runs === 1) {
            $test->travel($seconds)->seconds();

            try {
                app(IdempotentMiddleware::class)->handle(slowRequest(), $handler);
            } catch (Throwable $e) {
                $retry = $e;
            }
        }

        return new JsonResponse(['charge' => 'ch_'.$runs], 201);
    };

    app(IdempotentMiddleware::class)->handle(slowRequest(), $handler);

    return ['runs' => $runs, 'retry' => $retry];
}

it('does not run a request twice when the retry arrives after the conflict wait timeout', function () {
    $result = retryDuringSlowRequest(11);

    expect($result['runs'])->toBe(1)
        ->and($result['retry'])->toBeInstanceOf(ConflictException::class);
});

it('holds the lock for conflict.lock_timeout seconds', function () {
    config(['api-idempotency.conflict.lock_timeout' => 120]);
    app()->forgetInstance(IdempotencyManager::class);

    expect(retryDuringSlowRequest(100)['runs'])->toBe(1)
        ->and(app(IdempotencyManager::class)->getLockTimeout())->toBe(120);
});

it('resolves the lock timeout', function (mixed $lockTimeout, int $waitTimeout, int $expected) {
    config(['api-idempotency.conflict' => array_filter([
        'wait_timeout' => $waitTimeout,
        'lock_timeout' => $lockTimeout,
    ], fn ($value) => $value !== null)]);
    app()->forgetInstance(IdempotencyManager::class);

    expect(app(IdempotencyManager::class)->getLockTimeout())->toBe($expected);
})->with([
    'missing from a published config' => [null, 10, 60],
    'configured' => [300, 10, 300],
    'string from env' => ['90', 10, 90],
    'never below the wait timeout' => [5, 30, 30],
    'missing with a long wait timeout' => [null, 90, 90],
]);
