<?php

declare(strict_types=1);

namespace ZanHosting\ZanCache;

use RuntimeException;
use ZanHosting\ZanCache\_interface\ZanCache;
use function apcu_enabled;
use function function_exists;
use function hash;
use function sys_get_temp_dir;

/**
 * Default cache selection when no cache is provided: uses APCu if enabled,
 * otherwise falls back to a FileCache under the system temporary directory
 * scoped to this installation so separate installations stay isolated. Redis
 * and Memcached are not auto-detected because connection details are
 * application-specific. The detected instance is cached for the process.
 *
 * Because the system temp directory is shared by all users on the host,
 * FileCache will reject the directory if another user created it first; in
 * that case, callers must pass an explicit cache instance.
 */
final class ZanCacheDetector
{
    private static ?ZanCache $detected = null;

    /** @throws RuntimeException If APCu is unavailable and the fallback file cache directory is unsafe. */
    public static function detect(): ZanCache
    {
        if (self::$detected !== null) {
            return self::$detected;
        }
        if (function_exists('apcu_enabled') && apcu_enabled()) {
            return self::$detected = new ApcuCache();
        }
        $directory =
            sys_get_temp_dir()
            . '/zancache-'
            . hash(
                algo: 'xxh64',
                data: __DIR__,
            );
        try {
            return self::$detected = new FileCache(directory: $directory);
        } catch (RuntimeException $refused) {
            throw new RuntimeException(
                message: $refused->getMessage()
                    . ' Pass a cache of your own (a FileCache in a folder that only the application can write to, or Redis, or Memcached).',
                previous: $refused,
            );
        }
    }
}
