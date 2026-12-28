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
 * Byte serialization for byte-only caches (Redis, Memcached, and files).
 * Integers are stored as plain decimal digits so atomic increment() works;
 * all other values use PHP's serialize() format, which never begins with a
 * digit or minus sign, keeping the two formats unambiguous.
 *
 * Values may contain only strings, numbers, booleans, null, and arrays of
 * those values (up to 64 levels deep)—never objects or resources. Objects are
 * rejected on write and disallowed on unserialize() so tampered cache entries
 * cannot instantiate classes. Entries that fail to decode, contain objects, or
 * exceed the depth limit are treated as cache misses rather than errors.
 *
 * @internal
 */
final class CachedBytes
{
    /** @throws InvalidArgumentException If the value contains an object, a resource, or arrays nested too deeply. */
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
