<?php

declare(strict_types=1);

use Grazulex\ApiIdempotency\Drivers\CacheDriver;
use Grazulex\ApiIdempotency\Drivers\DynamoDbDriver;
use Grazulex\ApiIdempotency\Drivers\RedisDriver;
use Grazulex\ApiIdempotency\Support\IdempotencyRecord;
use Grazulex\ApiIdempotency\Support\StorageKey;
use Illuminate\Cache\CacheManager;

function storageKeyRecord(string $key, ?string $scope, string $body): IdempotencyRecord
{
    $now = new DateTimeImmutable;

    return new IdempotencyRecord(
        key: $key,
        scope: $scope,
        fingerprint: null,
        method: 'POST',
        path: 'api/orders',
        statusCode: 201,
        responseHeaders: [],
        responseBody: $body,
        responseSize: strlen($body),
        state: 'completed',
        createdAt: $now,
        expiresAt: $now->modify('+1 hour'),
    );
}

/**
 * @return array<string, array{?string, string, ?string, string}>
 */
function storageKeyPairs(): array
{
    return [
        // [scope A, key A, scope B, key B]: same raw concatenation, different owners
        'user id prefix' => ['1', '2abcdefghij', '12', 'abcdefghij'],
        'guest vs user' => [null, '12abcdefghij', '12', 'abcdefghij'],
        'separator in key' => [null, 'u1:abcdefghij', 'u1', 'abcdefghij'],
        'separator in scope and key' => ['a:b', 'abcdefghij', 'a', 'b:abcdefghij'],
        'escaped separator in key' => ['u1', '%3Aabcdefghij', 'u1', ':abcdefghij'],
    ];
}

it('keeps keys of the default key pattern unchanged', function () {
    expect(StorageKey::compose(null, 'pay_01HQ3K4M-abc'))->toBe('pay_01HQ3K4M-abc')
        ->and(StorageKey::compose('42', 'pay_01HQ3K4M-abc'))->toBe('42:pay_01HQ3K4M-abc')
        ->and(StorageKey::compose('2001:db8::1', 'pay_01HQ3K4M-abc'))->toBe('2001:db8::1:pay_01HQ3K4M-abc')
        ->and(StorageKey::compose('42', 'pay_01HQ3K4M-abc', '#'))->toBe('42#pay_01HQ3K4M-abc');
});

it('never gives two scope and key pairs the same storage key', function (?string $scopeA, string $keyA, ?string $scopeB, string $keyB) {
    expect(StorageKey::compose($scopeA, $keyA))->not->toBe(StorageKey::compose($scopeB, $keyB))
        ->and(StorageKey::compose($scopeA, $keyA, '#'))->not->toBe(StorageKey::compose($scopeB, $keyB, '#'));
})->with(storageKeyPairs());

it('isolates scopes in the cache driver', function (?string $scopeA, string $keyA, ?string $scopeB, string $keyB) {
    $driver = new CacheDriver(app(CacheManager::class), ['store' => 'array', 'prefix' => 'idempotency:'], 3600);

    $driver->store($keyB, storageKeyRecord($keyB, $scopeB, 'victim'), $scopeB);

    expect($driver->get($keyA, $scopeA))->toBeNull()
        ->and($driver->lock($keyA, $scopeA))->toBeTrue()
        ->and($driver->get($keyB, $scopeB)?->responseBody)->toBe('victim');
})->with(storageKeyPairs());

it('isolates scopes in the redis and dynamodb storage keys', function (?string $scopeA, string $keyA, ?string $scopeB, string $keyB) {
    $redis = (new ReflectionClass(RedisDriver::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty(RedisDriver::class, 'prefix'))->setValue($redis, 'idempotency:');
    $redisKey = fn (?string $scope, string $key) => (new ReflectionMethod(RedisDriver::class, 'buildKey'))->invoke($redis, $key, $scope);

    $dynamo = new DynamoDbDriver(['table' => 'idempotency_keys'], 3600);
    $dynamoKey = fn (?string $scope, string $key) => (new ReflectionMethod(DynamoDbDriver::class, 'buildCompositeKey'))->invoke($dynamo, $key, $scope);

    expect($redisKey($scopeA, $keyA))->not->toBe($redisKey($scopeB, $keyB))
        ->and($dynamoKey($scopeA, $keyA))->not->toBe($dynamoKey($scopeB, $keyB));
})->with(storageKeyPairs());

it('keeps the redis and dynamodb storage keys of existing records', function () {
    $redis = (new ReflectionClass(RedisDriver::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty(RedisDriver::class, 'prefix'))->setValue($redis, 'idempotency:');
    $dynamo = new DynamoDbDriver([], 3600);

    expect((new ReflectionMethod(RedisDriver::class, 'buildKey'))->invoke($redis, 'pay_abc123_unique', '42'))->toBe('idempotency:42:pay_abc123_unique')
        ->and((new ReflectionMethod(RedisDriver::class, 'buildKey'))->invoke($redis, 'pay_abc123_unique', null))->toBe('idempotency:pay_abc123_unique')
        ->and((new ReflectionMethod(DynamoDbDriver::class, 'buildCompositeKey'))->invoke($dynamo, 'pay_abc123_unique', '42'))->toBe('42#pay_abc123_unique')
        ->and((new ReflectionMethod(DynamoDbDriver::class, 'buildCompositeKey'))->invoke($dynamo, 'pay_abc123_unique', null))->toBe('pay_abc123_unique');
});
