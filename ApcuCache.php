<?php

declare(strict_types=1);

namespace ZanHosting\ZanCache;

use ZanHosting\ZanCache\_interface\ZanCache;
use function apcu_add;
use function apcu_delete;
use function apcu_fetch;
use function apcu_inc;
use function apcu_store;

/**
 * APCu-backed cache: shared across workers on a single machine and stored in
 * memory, so restarts clear it and older entries are evicted when memory runs
 * low. Like every cache in this package, it stores strings, numbers, booleans,
 * null, and arrays of those values, and rejects objects (CacheableValue) to
 * match the byte-based backends even though APCu could store them.
 */
final readonly class ApcuCache implements ZanCache
{
    public function get(string $key, mixed $default = null): mixed
    {
        $value = apcu_fetch($key, $success);
        return $success ? $value : $default;
    }

    // Call APCu functions positionally because their signatures differ between forms.
    public function set(string $key, mixed $value, int $ttl = 0): bool
    {
        CacheableValue::check(value: $value);
        return apcu_store($key, $value, $ttl);
    }

    public function add(string $key, mixed $value, int $ttl = 0): bool
    {
        CacheableValue::check(value: $value);
        return apcu_add($key, $value, $ttl);
    }

    public function increment(string $key, int $step = 1, int $ttl = 0): ?int
    {
        $count = apcu_inc(key: $key, step: $step, ttl: $ttl);
        return $count === false ? null : $count;
    }

    public function delete(string $key): bool
    {
        return apcu_delete($key);
    }
}
