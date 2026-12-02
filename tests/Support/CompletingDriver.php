<?php

declare(strict_types=1);

namespace Grazulex\ApiIdempotency\Tests\Support;

use Closure;
use Grazulex\ApiIdempotency\Contracts\StorageDriverInterface;
use Grazulex\ApiIdempotency\Support\IdempotencyRecord;

/**
 * Wraps a driver and runs a callback before the given get() call, to play
 * a concurrent request that completes while another one waits.
 */
class CompletingDriver implements StorageDriverInterface
{
    public int $gets = 0;

    public function __construct(
        private StorageDriverInterface $inner,
        private int $completeOnGet,
        private Closure $complete,
    ) {}

    public function get(string $key, ?string $scope = null): ?IdempotencyRecord
    {
        if (++$this->gets === $this->completeOnGet) {
            ($this->complete)($this->inner, $key, $scope);
        }

        return $this->inner->get($key, $scope);
    }

    public function store(string $key, IdempotencyRecord $record, ?string $scope = null): bool
    {
        return $this->inner->store($key, $record, $scope);
    }

    public function lock(string $key, ?string $scope = null, int $timeout = 10): bool
    {
        return $this->inner->lock($key, $scope, $timeout);
    }

    public function unlock(string $key, ?string $scope = null): bool
    {
        return $this->inner->unlock($key, $scope);
    }

    public function isLocked(string $key, ?string $scope = null): bool
    {
        return $this->inner->isLocked($key, $scope);
    }

    public function forget(string $key, ?string $scope = null): bool
    {
        return $this->inner->forget($key, $scope);
    }

    public function cleanup(): int
    {
        return $this->inner->cleanup();
    }

    public function stats(): array
    {
        return $this->inner->stats();
    }

    public function list(int $limit = 20): array
    {
        return $this->inner->list($limit);
    }
}
