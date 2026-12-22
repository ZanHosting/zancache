<?php

declare(strict_types=1);

namespace ZanHosting\ZanCache;

use InvalidArgumentException;
use function is_array;
use function is_object;
use function is_resource;

/**
 * What every cache of this package keeps: text, numbers, booleans, null
 * and lists of them, never an object or a resource. One check, one
 * message, for the backends that keep bytes (CachedBytes) and for APCu
 * alike, so a program that works on one works on all, and the refusal
 * shows on a developer's machine, not on the server.
 */
final class CacheableValue
{
    /** The deepest list in a list that is kept: more is refused, so that an array holding itself ends. */
    private const int DEEPEST = 64;

    /** The most values looked at in one value: a list that holds the same list twice at every level is small to store and enormous to walk. No real cached value comes near it. */
    private const int MOST_VALUES = 1_000_000;

    /** @throws InvalidArgumentException An object or a resource, lists nested deeper than 64 levels (also a list that holds itself), or more than a million values. */
    public static function check(mixed $value): void
    {
        if (self::cannotBeKept(value: $value)) {
            throw new InvalidArgumentException(
                message: 'A cache keeps only text, numbers, booleans, null and lists of them (nested at most 64 levels, at most a million values), not an object or a resource: cache its fields as an array and build the object again when you read it.',
            );
        }
    }

    /** Whether it holds an object or a resource, lists nested deeper than 64 levels (an entry that refers to itself goes on without end), or more than a million values (the same list held twice at every level doubles the work with each). */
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
