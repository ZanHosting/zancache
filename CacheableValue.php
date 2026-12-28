<?php

declare(strict_types=1);

namespace ZanHosting\ZanCache;

use InvalidArgumentException;
use function is_array;
use function is_object;
use function is_resource;

/**
 * Value validation shared by every cache in this package: only strings,
 * numbers, booleans, null, and arrays of those values are allowed—never
 * objects or resources. Using the same check and error message for both
 * byte-backed caches (CachedBytes) and APCu ensures code that works on one
 * backend works on all of them and fails early during development.
 *
 * @internal
 */
final class CacheableValue
{
    /** Maximum array nesting depth allowed; deeper nesting (including self-referential arrays) is rejected. */
    private const int DEEPEST = 64;

    /** Maximum total values visited when validating a single entry, guarding against DAG-style exponential blowup. */
    private const int MOST_VALUES = 1_000_000;

    /** @throws InvalidArgumentException If the value contains an object or resource, nests deeper than 64 levels, or visits more than a million values. */
    public static function check(mixed $value): void
    {
        if (self::cannotBeKept(value: $value)) {
            throw new InvalidArgumentException(
                message: 'A cache keeps only text, numbers, booleans, null and lists of them (nested at most 64 levels, at most a million values), not an object or a resource: cache its fields as an array and build the object again when you read it.',
            );
        }
    }

    /** Checks recursively for objects, resources, nesting deeper than 64 levels, or more than a million visited values. */
    public static function cannotBeKept(mixed $value): bool
    {
        $left = self::MOST_VALUES;
        return self::walk(value: $value, depth: 0, left: $left);
    }

    private static function walk(mixed $value, int $depth, int &$left): bool
    {
        if (--$left < 0) {
            return true;
        }
        if (is_object(value: $value) || is_resource(value: $value)) {
            return true;
        }
        if (!is_array(value: $value)) {
            return false;
        }
        if ($depth >= self::DEEPEST) {
            return true;
        }
        foreach ($value as $inner) {
            if (self::walk(value: $inner, depth: $depth + 1, left: $left)) {
                return true;
            }
        }
        return false;
    }
}
