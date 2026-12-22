<?php

declare(strict_types=1);

namespace ZanHosting\ZanCache\_interface;

/**
 * A cache the workers that share it read and write: on one machine
 * (APCu, a folder of files) or on every machine that reaches it (Redis,
 * Memcached, or an application's own). A value is text, a number, a
 * boolean, null, or an array of these, and our packages cache nothing else:
 * to keep an object, keep its fields and build it again when it is read.
 * The caches of this package refuse an object (`InvalidArgumentException`),
 * so a program that works on one works on all. A cache of your own may
 * accept more, as some applications' own do, but our packages never rely on it. A TTL
 * is in seconds, 0 keeping the value until the cache lets it go.
 */
interface ZanCache
{
    /**
     * The value kept under `key`, or `default` when there is none.
     *
     * @phpstan-impure Another worker may change the value between two reads.
     */
    public function get(string $key, mixed $default = null): mixed;

    /** Keep `value` under `key`; false when it was not kept. */
    public function set(string $key, mixed $value, int $ttl = 0): bool;

    /**
     * Keep `value` under `key` only when nothing is kept there yet: of
     * two workers adding at once, only one is told true, so it works as
     * a lock.
     */
    public function add(string $key, mixed $value, int $ttl = 0): bool;

    /**
     * Add `step` to the count kept under `key`, starting it at `step`,
     * kept for `ttl`, when there is none; the new count, or null when
     * the cache could not count.
     */
    public function increment(string $key, int $step = 1, int $ttl = 0): ?int;

    /** Forget what is kept under `key`; false when nothing was. */
    public function delete(string $key): bool;
}
