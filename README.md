# zancache

`zancache` is a small PHP caching library built around a minimal key-value interface (`ZanCache`) with atomic `add()` and `increment()` operations. Use it when your PHP application or library needs a uniform cache API backed by APCu, local files, Redis/Valkey, or Memcached without pulling in a full framework.

## Installation

```sh
composer require zanhosting/zancache
```

ZanHosting's PHP libraries are released together under one version number, and libraries that use each other must have the same version. Update them all at once, because Composer can leave a library unchanged when you name only that one:

```sh
composer update "zanhosting/*"
```

Versions follow [Calendar Versioning](https://calver.org) as year, month, and count: `2026.12.0` is the first version of December 2026. Code that works with one version keeps working with every later version of the same year, unless a security fix makes a change unavoidable. Anything marked `@internal` can change in any version.

Requires PHP 8.5 or newer with the `hash` extension, plus whichever optional backend extension you use (`apcu` for `ApcuCache`, `redis` for `RedisCache`, or `memcached` for `MemcachedCache`).

## Usage

### Auto-detect a local cache

`ZanCacheDetector::detect()` picks APCu when it is enabled and otherwise creates a `FileCache` in the system temporary directory. If that temporary directory isn't safe to use, it throws an exception so you can pass a cache of your own.

```php
<?php

declare(strict_types=1);

use ZanHosting\ZanCache\ZanCacheDetector;

$cache = ZanCacheDetector::detect(); // Uses ApcuCache if enabled, otherwise falls back to FileCache

$cache->set(key: 'greeting', value: 'hello', ttl: 60);
$value = $cache->get(key: 'greeting', default: 'fallback');

// Atomic lock-style insert:
if ($cache->add(key: 'job-lock', value: 1, ttl: 30)) {
    // Only one worker enters here.
    $cache->delete(key: 'job-lock');
}

// Atomic counter:
$hits = $cache->increment(key: 'hits:home', step: 1, ttl: 3600);
```

### Explicit backends

```php
<?php

declare(strict_types=1);

use ZanHosting\ZanCache\ApcuCache;
use ZanHosting\ZanCache\FileCache;
use ZanHosting\ZanCache\MemcachedCache;
use ZanHosting\ZanCache\RedisCache;

$apcu = new ApcuCache();
$files = new FileCache(directory: '/var/cache/myapp');
$redis = new RedisCache($connectedRedisClient);       // do not configure a phpredis serializer
$memcached = new MemcachedCache($configuredMemcached); // servers must already be added
```

## Main components

- `ZanCache`: Minimal key-value cache interface supporting `get()`, `set()`, `delete()`, `add()`, and `increment()`.
- `ZanCacheDetector`: Automatically selects `ApcuCache` when available, falling back to `FileCache`.
- `ApcuCache`, `FileCache`, `RedisCache`, and `MemcachedCache`: Cache backend implementations for APCu, local files, Redis/Valkey, and Memcached.

## Notes

- `ttl` is measured in seconds. Passing `0` keeps an entry until the backend evicts or deletes it.
- Every backend, `ApcuCache` included, stores strings, numbers, booleans, `null`, and arrays of these, nested up to 64 levels deep and containing up to 1,000,000 total values. Passing anything else (including an object) to `set()` or `add()` throws `InvalidArgumentException`. In `FileCache`, `RedisCache`, and `MemcachedCache`, an entry that can't be read, holds an object, or exceeds these limits reads back as a miss rather than an error. Still, keep every cache backend writable only by your application, because anyone who can write to a cache controls what values and keys your application reads back.
- **`FileCache` requires a private directory:** Before reading or writing anything, the constructor creates the directory with mode `0700` if it is missing and throws a `RuntimeException` explaining why if the path is a symbolic link, is owned by another user, or is writable by group or others. Cache files and the lock file are created with mode `0600`. On a shared server, another account could create the folder `ZanCacheDetector` chooses under the system temporary directory before you do; when that happens, the detector throws instead of choosing another path. Pass `FileCache` a dedicated directory of your own (as shown above), or use Redis or Memcached.
- `FileCache` writes under an exclusive `flock` on `.lock` and atomically renames `.writing` into place so lockless readers see either the complete file or nothing. Roughly 1 in 1,000 writes sweeps expired files.
- `RedisCache` and `MemcachedCache` share entries across machines. Keys of `MemcachedCache` are subject to Memcached's 250-byte limit with no spaces or control characters, and TTLs longer than 30 days are converted to Unix timestamps.

## Security, contributing, and license

- **Security:** To report a vulnerability privately, follow the instructions in [SECURITY.md](SECURITY.md).
- **Contributing:** See [CONTRIBUTING.md](CONTRIBUTING.md) before opening a pull request.
- **License:** Licensed under the [Apache License 2.0](LICENSE).
