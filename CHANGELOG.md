# Changelog

All notable changes to this project will be documented in this file.

## [1.5.0](https://github.com/Grazulex/laravel-api-idempotency/releases/tag/v1.5.0) (2026-12-02)

### Security

- Storage keys keep the scope and the idempotency key apart (`scope:key`, separator escaped), so records of different users can no longer collide in the `cache` driver. See [GHSA-5g97-899p-3rq2](https://github.com/Grazulex/laravel-api-idempotency/security/advisories/GHSA-5g97-899p-3rq2).
- The `idempotent` middleware always runs after authentication, route binding, authorization and rate limiting of the same route, whatever the declared order.
- `wait` strategy: a request with a different payload gets a 422 instead of the stored response.

### Fixed

- `database` driver: a key whose response is not stored (5xx, exception) is released, an expired lock is taken over, and an insert race returns 409 instead of 500.
- The `tenant` resolver accepts integer scopes and bound models.

### Added

- `conflict.lock_timeout` option (`API_IDEMPOTENCY_LOCK_TIMEOUT`, 60 s by default, never less than `wait_timeout`).

### Upgrade notes

- `cache` driver: scoped keys change format, so records stored before the upgrade are not found for up to one TTL (24 h by default).

## [1.2.0](https://github.com/Grazulex/laravel-api-idempotency/releases/tag/v1.2.0) (2026-10-08)

### Changed

- **Minimum PHP version is now 8.4**: PHP 8.3 is no longer supported (#6)
- CI test matrix now runs PHP 8.4 and 8.5 (#6)

## [1.1.0](https://github.com/Grazulex/laravel-api-idempotency/releases/tag/v1.1.0) (2026-09-17)

### Added

- Laravel 13 support (`illuminate/*` `^12.0|^13.0`)

### Changed

- PHP 8.3 remains the minimum version; PHP 8.4 is now part of the test matrix
- Dev dependencies updated: Orchestra Testbench `^10.0|^11.0`, Pest `^3.8|^4.0`, Pest Laravel plugin `^3.2|^4.0`
- CI matrix now runs PHP 8.3 / 8.4 against Laravel 12 / 13 with `prefer-lowest` and `prefer-stable` dependency sets
- PHPStan configuration no longer fails on unmatched ignore patterns across supported Larastan versions
- Code style aligned with the current Laravel Pint preset (imports only, no behaviour change)

### Removed

- Laravel 11 support (end of life)

## [1.0.0](https://github.com/Grazulex/laravel-api-idempotency/releases/tag/v1.0.0) (2026-02-04)

### Features

- initial implementation of Laravel API Idempotency package ([fa5925f](https://github.com/Grazulex/laravel-api-idempotency/commit/fa5925f432f7c9ee82736809e2b73c3a6fd5d13d))

### Documentation

- simplify README to match laravel-apiroute style ([3a44c94](https://github.com/Grazulex/laravel-api-idempotency/commit/3a44c94b573673f7793f44a2e92d7b3b203863c7))
