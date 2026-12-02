<?php

declare(strict_types=1);

namespace Grazulex\ApiIdempotency\Support;

/**
 * Builds the storage key of an idempotency record from its scope and key.
 *
 * The scope and the key are joined with a separator, and the separator is
 * escaped in the key, so two different (scope, key) pairs never share a
 * storage key: "1" + "2abc" and "12" + "abc" stay apart, and an unscoped
 * key never reaches a scoped record. Keys accepted by the default key
 * pattern contain neither "%" nor the separator and are left unchanged.
 */
final class StorageKey
{
    public static function compose(?string $scope, string $key, string $separator = ':'): string
    {
        $key = self::escape($key, $separator);

        return $scope === null ? $key : $scope.$separator.$key;
    }

    private static function escape(string $key, string $separator): string
    {
        if (! str_contains($key, '%') && ! str_contains($key, $separator)) {
            return $key;
        }

        return strtr($key, [
            '%' => '%25',
            $separator => '%'.strtoupper(bin2hex($separator)),
        ]);
    }
}
