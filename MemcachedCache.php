<?php

declare(strict_types=1);

namespace ZanHosting\ZanCache;

use Memcached;
use ZanHosting\ZanCache\_interface\ZanCache;
use function is_int;
use function is_string;
use function time;

/**
 * Memcached-backed cache using the memcached extension, shared across all
 * machines connected to the configured servers. Pass a client that already has
 * its servers added. Values are encoded with CachedBytes; keys may be up to
 * 250 bytes and must not contain spaces or control characters.
 */
final readonly class MemcachedCache implements ZanCache
{
    /** Memcached interprets TTLs greater than 30 days as Unix timestamps. */
    private const int LONGEST_RELATIVE_TTL = 2_592_000;

    public function __construct(private Memcached $memcached) {}

    public function get(string $key, mixed $default = null): mixed
    {
        $bytes = $this->memcached->get($key);
        return is_string(value: $bytes)
            ? CachedBytes::value(bytes: $bytes)
            : $default;
    }

    public function set(string $key, mixed $value, int $ttl = 0): bool
    {
        return $this->memcached->set(
            $key,
            CachedBytes::of(value: $value),
            self::expiration(ttl: $ttl),
        );
    }

    public function add(string $key, mixed $value, int $ttl = 0): bool
    {
        return $this->memcached->add(
            $key,
            CachedBytes::of(value: $value),
            self::expiration(ttl: $ttl),
        );
    }

    /**
     * Memcached only increments existing keys, so initialize a missing key
     * to `step`. If another worker creates it concurrently, increment theirs.
     */
    public function increment(string $key, int $step = 1, int $ttl = 0): ?int
    {
        $count = $this->memcached->increment($key, $step);
        if (is_int(value: $count)) {
            return $count;
        }
        if ($this->memcached->add(
            $key,
            (string)$step,
            self::expiration(ttl: $ttl),
        )) {
            return $step;
        }
        $count = $this->memcached->increment($key, $step);
        return is_int(value: $count) ? $count : null;
    }

    public function delete(string $key): bool
    {
        return $this->memcached->delete($key);
    }

    private static function expiration(int $ttl): int
    {
        return $ttl > self::LONGEST_RELATIVE_TTL ? time() + $ttl : $ttl;
    }
}
