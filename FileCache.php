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
 * The cache as files in one folder: shared by the workers of one machine,
 * and kept across restarts. The slowest cache, for a server with no other.
 * Each key is a file named by its SHA-256, holding when it ends (8 bytes,
 * 0 for never) and its value as CachedBytes writes it. Every write holds
 * the folder's one lock file, so add() and increment() see no write in
 * between, and lands by renaming a finished file into place, so a read,
 * which takes no lock, sees a whole file or none. About one write in
 * SWEEP_ODDS also deletes the ended files.
 *
 * The folder must be the application's own: a cache holds the keys and tokens
 * its callers trust, so whoever can write in the folder can plant their own
 * JWKS keys, address pins and tokens, and what a package then trusts is
 * theirs. (Entries are read without building any object, so this is not about
 * code in an entry; it is about what the entry says.) So the
 * constructor, before anything is read or written, makes the folder with
 * 0700 when it is missing and refuses one that is a link, that belongs to
 * another user or that group or others can write to.
 */
final class FileCache implements ZanCache
{
    private const int SWEEP_ODDS = 1000;

    private const string LOCK_FILE = '.lock';

    private const string WRITING_FILE = '.writing';

    /** @var resource|null The lock file, opened at this cache's first write. */
    private $lock = null;

    /** @throws RuntimeException when the folder is not safe to keep entries in */
    public function __construct(private readonly string $directory)
    {
        if (!is_dir(filename: $directory)) {
            // Another worker may make it at the same moment, and so may
            // anyone else: it is looked at, not trusted, below.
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
        // A file made now belongs to the user this process runs as, so a
        // folder made by someone else shows as another owner.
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

    /** A file can always count, so the count is never null. */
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
            // A missing file is the answer, not a fault.
            return @unlink(filename: $this->path(key: $key));
        } finally {
            $this->unlock();
        }
    }

    private function path(string $key): string
    {
        return $this->directory . '/' . hash(algo: 'sha256', data: $key);
    }

    /** The file at `path` while it has not ended; null when there is none. */
    private function read(string $path): ?string
    {
        // A missing file is the answer, not a fault.
        $file = @file_get_contents(filename: $path);
        if ($file === false || strlen($file) < 8) {
            return null;
        }
        $endsAt = unpack(format: 'J', string: $file)[1];
        return $endsAt !== 0 && $endsAt <= time() ? null : $file;
    }

    /** Write `value` under `key` with the lock held. */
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

    /** Put `file` at `path` whole: written aside, then renamed into place. */
    private function land(string $path, string $file): void
    {
        $writing = $this->directory . '/' . self::WRITING_FILE;
        // Only the owner reads what is kept: tokens and keys among it.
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

    /** Delete the files that have ended, with the lock held. */
    private function sweep(): void
    {
        foreach (scandir(directory: $this->directory) ?: [] as $name) {
            if ($name[0] === '.') {
                continue;
            }
            $path = $this->directory . '/' . $name;
            if ($this->read(path: $path) === null) {
                // Another sweep or delete may have taken it first.
                @unlink(filename: $path);
            }
        }
    }

    /** Take the folder's lock, opening its file at the first write. */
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
