<?php

declare(strict_types=1);

namespace ZanHosting\ZanCache\_interface;

/**
 * Shared cache interface usable across workers on a single machine (APCu,
 * file directory) or across multiple machines (Redis, Memcached, or a custom
 * backend). Cached values must be strings, numbers, booleans, null, or arrays
 * of those types—to cache an object, store its fields and reconstruct it on
 * read. Built-in backends throw InvalidArgumentException for objects so code
 * behaves consistently across backends. TTL is in seconds; 0 means no expiry.
 */
interface ZanCache
{
    /**
     * Returns the value stored under `key`, or `default` if absent.
     *
     * @phpstan-impure Another worker may update the value between reads.
     */
    public function get(string $key, mixed $default = null): mixed;

    /** Stores `value` under `key`; returns false if the write failed. */
    public function set(string $key, mixed $value, int $ttl = 0): bool;

    /**
     * Stores `value` under `key` only if it does not already exist. Only one
     * concurrent caller receives true, so this can be used as a lock.
     */
    public function add(string $key, mixed $value, int $ttl = 0): bool;

    /**
     * Adds `step` to the integer counter under `key`, initializing it to
     * `step` with the given `ttl` if missing. Returns the new count, or null
     * if the backend could not perform the increment.
     */
    public function increment(string $key, int $step = 1, int $ttl = 0): ?int;

    /** Removes the entry for `key`; returns false if nothing was removed. */
    public function delete(string $key): bool;
}
