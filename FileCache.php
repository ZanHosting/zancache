<?php

declare(strict_types=1);

namespace ZanHosting\ZanCache;

use RuntimeException;
use ZanHosting\ZanCache\_interface\ZanCache;
use function bin2hex;
use function clearstatcache;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function fileowner;
use function fileperms;
use function flock;
use function fopen;
use function hash;
use function is_dir;
use function is_link;
use function mkdir;
use function mt_rand;
use function pack;
use function random_bytes;
use function rename;
use function scandir;
use function strlen;
use function substr;
use function time;
use function umask;
use function unlink;
use function unpack;
use const LOCK_EX;
use const LOCK_UN;

/**
 * File-backed cache stored in a single directory: shared across workers on one
 * machine and persisted across restarts. It is the slowest backend, intended
 * for servers without APCu, Redis, or Memcached. Each key maps to a file named
 * by its SHA-256 hash containing an 8-byte expiration timestamp (0 for no
 * expiry) followed by the value encoded by CachedBytes. Writes acquire a
 * single directory lock so add() and increment() stay atomic, and replace
 * entries via rename() so lockless reads always see either a complete file or
 * nothing. Roughly one write in SWEEP_ODDS also removes expired files.
 *
 * The directory must be private to this application: cached data includes
 * JWKS keys, pinned addresses, and tokens, so anyone who can write to the
 * directory could tamper with what callers trust. The constructor creates the
 * directory with mode 0700 if missing, and rejects a symlink, a directory owned
 * by another user, or one that its group or others can write to.
 */
final class FileCache implements ZanCache
{
    private const int SWEEP_ODDS = 1000;

    private const string LOCK_FILE = '.lock';

    private const string WRITING_FILE = '.writing';

    /** @var resource|null Lock file handle, opened lazily on the first write. */
    private $lock = null;

    /** @throws RuntimeException If the directory is not safe to use as a cache store. */
    public function __construct(private readonly string $directory)
    {
        if (!is_dir(filename: $directory)) {
            // Another worker or user may create the directory concurrently; validate it below.
            @mkdir(directory: $directory, permissions: 0o700, recursive: true);
        }
        clearstatcache();
        if (
            !is_dir(filename: $directory)
            || is_link(filename: $directory)
            || (fileperms(filename: $directory) & 0o022) !== 0
        ) {
            throw new RuntimeException(
                message: "The file cache folder {$directory} must be a real folder that only its owner can write to.",
            );
        }
        // A newly created file is owned by this process's user, letting us verify directory ownership.
        $probe = $directory . '/.probe-' . bin2hex(string: random_bytes(length: 8));
        $handle = @fopen(filename: $probe, mode: 'x');
        if ($handle === false) {
            throw new RuntimeException(
                message: "The file cache cannot write in {$directory}: it may belong to another user.",
            );
        }
        fclose(stream: $handle);
        $mine = fileowner(filename: $probe) === fileowner(filename: $directory);
        unlink(filename: $probe);
        if (!$mine) {
            throw new RuntimeException(
                message: "The file cache folder {$directory} belongs to another user.",
            );
        }
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $file = $this->read(path: $this->path(key: $key));
        return $file === null
            ? $default
            : CachedBytes::value(
                bytes: substr(
                    $file,
                    8,
                ),
            );
    }

    public function set(string $key, mixed $value, int $ttl = 0): bool
    {
        $this->lock();
        try {
            $this->write(key: $key, value: $value, ttl: $ttl);
        } finally {
            $this->unlock();
        }
        return true;
    }

    public function add(string $key, mixed $value, int $ttl = 0): bool
    {
        $this->lock();
        try {
            $path = $this->path(key: $key);
            if ($this->read(path: $path) !== null) {
                return false;
            }
            $this->write(key: $key, value: $value, ttl: $ttl);
        } finally {
            $this->unlock();
        }
        return true;
    }

    /** File-backed counters are always supported, so the return value is never null. */
    public function increment(string $key, int $step = 1, int $ttl = 0): int
    {
        $this->lock();
        try {
            $path = $this->path(key: $key);
            $file = $this->read(path: $path);
            if ($file === null) {
                $this->write(key: $key, value: $step, ttl: $ttl);
                return $step;
            }
            $count = CachedBytes::value(bytes: substr($file, 8)) + $step;
            $this->land(
                path: $path,
                file: substr($file, 0, 8) . CachedBytes::of(value: $count),
            );
            return $count;
        } finally {
            $this->unlock();
        }
    }

    public function delete(string $key): bool
    {
        $this->lock();
        try {
            // A missing file is a cache miss, not an error.
            return @unlink(filename: $this->path(key: $key));
        } finally {
            $this->unlock();
        }
    }

    private function path(string $key): string
    {
        return $this->directory . '/' . hash(algo: 'sha256', data: $key);
    }

    /** Returns the contents of `path` if it has not expired, or null otherwise. */
    private function read(string $path): ?string
    {
        // A missing file is a cache miss, not an error.
        $file = @file_get_contents(filename: $path);
        if ($file === false || strlen($file) < 8) {
            return null;
        }
        $endsAt = unpack(format: 'J', string: $file)[1];
        return $endsAt !== 0 && $endsAt <= time() ? null : $file;
    }

    /** Writes `value` under `key`; caller must hold the directory lock. */
    private function write(string $key, mixed $value, int $ttl): void
    {
        $endsAt = $ttl > 0 ? time() + $ttl : 0;
        $this->land(
            path: $this->path(key: $key),
            file: pack('J', $endsAt) . CachedBytes::of(value: $value),
        );
        if (mt_rand(1, self::SWEEP_ODDS) === 1) {
            $this->sweep();
        }
    }

    /** Atomically writes `file` to `path` via a temporary file and rename(). */
    private function land(string $path, string $file): void
    {
        $writing = $this->directory . '/' . self::WRITING_FILE;
        // Restrict file permissions to the owner because entries may contain tokens and keys.
        $previous = umask(0o077);
        try {
            $written =
                file_put_contents(filename: $writing, data: $file) !== false
                && rename(from: $writing, to: $path);
        } finally {
            umask($previous);
        }
        if (!$written) {
            throw new RuntimeException(
                message: "The file cache cannot write in {$this->directory}.",
            );
        }
    }

    /** Removes expired cache files; caller must hold the directory lock. */
    private function sweep(): void
    {
        foreach (scandir(directory: $this->directory) ?: [] as $name) {
            if ($name[0] === '.') {
                continue;
            }
            $path = $this->directory . '/' . $name;
            if ($this->read(path: $path) === null) {
                // Another sweep or delete may have removed the file already.
                @unlink(filename: $path);
            }
        }
    }

    /** Acquires the directory lock, opening the lock file on first write. */
    private function lock(): void
    {
        if ($this->lock === null) {
            $previous = umask(0o077);
            try {
                $lock = @fopen(
                    filename: $this->directory . '/' . self::LOCK_FILE,
                    mode: 'c',
                );
            } finally {
                umask($previous);
            }
            if ($lock === false) {
                throw new RuntimeException(
                    message: "The file cache cannot write in {$this->directory}.",
                );
            }
            $this->lock = $lock;
        }
        flock(stream: $this->lock, operation: LOCK_EX);
    }

    private function unlock(): void
    {
        flock(stream: $this->lock, operation: LOCK_UN);
    }
}
