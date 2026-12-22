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
 * The cache a package uses when it is given none: APCu when it is on,
 * else a FileCache in the system's temporary folder, named for this
 * installation so two on one server stay apart. Redis and Memcached are
 * never found this way, since only the application knows where they are
 * and how to sign in. Found once per process, then kept.
 *
 * The temporary folder is shared with every account on the machine, so
 * anyone could have made this folder first. FileCache then refuses it, and
 * there is no second choice: the caller passes a cache of its own.
 */
final class ZanCacheDetector
{
    private static ?ZanCache $detected = null;

    /** @throws RuntimeException when APCu is off and the file cache's folder is not the application's own */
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
