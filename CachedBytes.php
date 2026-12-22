<?php

declare(strict_types=1);

namespace ZanHosting\ZanCache;

use InvalidArgumentException;
use function is_int;
use function restore_error_handler;
use function serialize;
use function set_error_handler;
use function unserialize;

/**
 * Values as bytes, for a cache that keeps only bytes (Redis, Memcached,
 * a file). A whole number is kept as its digits, so the cache can count
 * it (increment()); anything else in PHP's own format, which never starts
 * with a digit or a minus sign, so the first byte tells the two apart.
 *
 * A value holds text, numbers, booleans, null and lists of them (nested
 * at most 64 levels), never an object or a resource: one is refused when
 * it is written, and what is read back is never built into an object, so
 * an entry planted in the store cannot start anything. An entry that does
 * not decode (written by another program or an older version, or cut
 * short), that holds an object, or that nests too deep (one that refers to
 * itself does), is a miss, never an error, so the caller fetches the value
 * again.
 */
final class CachedBytes
{
    /** @throws InvalidArgumentException An object, a resource, or lists nested too deep. */
    public static function of(mixed $value): string
    {
        if (is_int(value: $value)) {
            return (string)$value;
        }
        CacheableValue::check(value: $value);
        return serialize(value: $value);
    }

    public static function value(string $bytes): mixed
    {
        if ($bytes === '') {
            return null;
        }
        $first = $bytes[0];
        if ($first === '-' || ($first >= '0' && $first <= '9')) {
            return (int)$bytes;
        }
        set_error_handler(callback: static fn(): bool => true);
        try {
            $value = unserialize(
                data: $bytes,
                options: ['allowed_classes' => false],
            );
        } finally {
            restore_error_handler();
        }
        if ($value === false && $bytes !== 'b:0;') {
            return null;
        }
        return CacheableValue::cannotBeKept(value: $value) ? null : $value;
    }
}
