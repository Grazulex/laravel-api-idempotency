<?php

declare(strict_types=1);

use Grazulex\ApiIdempotency\Http\Middleware\IdempotentMiddleware;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

beforeEach(function () {
    config([
        'api-idempotency.scope.enabled' => true,
        'api-idempotency.scope.resolver' => 'user',
        'api-idempotency.logging.enabled' => false,
    ]);
});

function scopedRequest(string $key, ?string $userId, array $body = ['item' => 'book']): Request
{
    $request = Request::create('/api/orders', 'POST', $body);
    $request->headers->set('Idempotency-Key', $key);
    $request->setUserResolver(fn () => $userId === null ? null : new GenericUser(['id' => $userId]));

    return $request;
}

it('does not replay a response cached for another user whose id and key concatenate the same', function (?string $attacker, string $attackerKey) {
    app(IdempotentMiddleware::class)->handle(
        scopedRequest('abcdefghij-order', '12'),
        fn () => new JsonResponse(['card' => '4111-xxxx-xxxx-1212'], 201),
    );

    $executed = false;
    $response = app(IdempotentMiddleware::class)->handle(
        scopedRequest($attackerKey, $attacker),
        function () use (&$executed) {
            $executed = true;

            return new JsonResponse(['card' => 'own'], 201);
        },
    );

    expect($executed)->toBeTrue()
        ->and($response->headers->get('X-Idempotent-Replayed'))->toBe('false')
        ->and($response->getContent())->not->toContain('4111');
})->with([
    'user 1' => ['1', '2abcdefghij-order'],
    'guest' => [null, '12abcdefghij-order'],
]);

it('does not let a user plant the response another user receives', function () {
    app(IdempotentMiddleware::class)->handle(
        scopedRequest('2predictable-key-001', '1', ['plan' => 'pro']),
        fn () => new JsonResponse(['subscription' => 'sub_ATTACKER'], 201),
    );

    $response = app(IdempotentMiddleware::class)->handle(
        scopedRequest('predictable-key-001', '12', ['plan' => 'pro']),
        fn () => new JsonResponse(['subscription' => 'sub_VICTIM'], 201),
    );

    expect($response->getContent())->toContain('sub_VICTIM');
});

it('still replays the response to the user who stored it', function () {
    app(IdempotentMiddleware::class)->handle(scopedRequest('own-key-00000001', '12'), fn () => new JsonResponse(['n' => 1], 201));

    $response = app(IdempotentMiddleware::class)->handle(scopedRequest('own-key-00000001', '12'), fn () => new JsonResponse(['n' => 2], 201));

    expect($response->headers->get('X-Idempotent-Replayed'))->toBe('true')
        ->and($response->getContent())->toBe('{"n":1}');
});
