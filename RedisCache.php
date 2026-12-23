<?php

declare(strict_types=1);

namespace ZanHosting\ZanCache;

use Redis;
use ZanHosting\ZanCache\_interface\ZanCache;
use function is_int;
use function is_string;

/**
 * Redis/Valkey-backed cache using the phpredis extension, shared across all
 * machines connected to the server. Pass an already-connected, authenticated
 * client without a custom serializer; values are encoded with CachedBytes.
 */
final readonly class RedisCache implements ZanCache
{
    public function __construct(private Redis $redis) {}

    public function get(string $key, mixed $default = null): mixed
    {
        $bytes = $this->redis->get($key);
        return is_string(value: $bytes)
            ? CachedBytes::value(bytes: $bytes)
            : $default;
    }

    public function set(string $key, mixed $value, int $ttl = 0): bool
    {
        return (
            $this->redis->set(
                $key,
                CachedBytes::of(value: $value),
                $ttl > 0 ? ['ex' => $ttl] : null,
            ) === true
        );
    }

    public function add(string $key, mixed $value, int $ttl = 0): bool
    {
        return (
            $this->redis->set(
                $key,
                CachedBytes::of(value: $value),
                $ttl > 0 ? ['nx', 'ex' => $ttl] : ['nx'],
            ) === true
        );
    }

    /**
     * Redis initializes missing keys to zero before incrementing, so when
     * the returned value equals `step`, this call created the key and sets its TTL.
     */
    public function increment(string $key, int $step = 1, int $ttl = 0): ?int
    {
        $count = $this->redis->incrBy($key, $step);
        if (!is_int(value: $count)) {
            return null;
        }
        if ($ttl > 0 && $count === $step) {
            $this->redis->expire($key, $ttl);
        }
        return $count;
    }

    public function delete(string $key): bool
    {
        return $this->redis->del($key) === 1;
    }
}
