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
 * The cache in APCu: shared by the workers of one machine, kept in its
 * memory, so a restart empties it and it lets the oldest values go when
 * it runs short. Like every cache here it keeps text, numbers, booleans,
 * null and lists of them, and refuses an object (CacheableValue), as the
 * byte backends do, although APCu could keep one.
 */
final readonly class ApcuCache implements ZanCache
{
    public function get(string $key, mixed $default = null): mixed
    {
        $value = apcu_fetch($key, $success);
        return $success ? $value : $default;
    }

    // APCu's functions are called positionally: its own signatures name their first parameter for either form.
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
