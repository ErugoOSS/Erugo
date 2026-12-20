<?php

namespace App\Support;

use RuntimeException;

/**
 * An exclusive lock on a folder of stored files (a share's or a live
 * share's folder, or one of their subfolders), across processes.
 *
 * Everything that puts a new file in place of a name, or removes a name, in
 * such a folder holds it: StorageEncryption when it swaps an encrypted or
 * decrypted file in, and the controllers that add, replace or remove files.
 * Each checks that a name is still what it expects and changes it while
 * holding the lock, so neither undoes the other.
 *
 * Several folders are locked in one sorted order, so two processes that
 * lock the same folders (hard links of a cloned share) never wait on each
 * other. The lock files are kept in storage/framework/locks, one per folder,
 * and hold the folder's path. removeUnused() removes those of folders that
 * are gone; a lock is only held once its file is checked to still be at
 * its name, so removing one never lets two processes hold the same lock.
 *
 * The folder and the lock files are made for the owner and group only
 * (0770 and 0660 at most), never chmod-ed afterwards, and a symbolic link
 * in their place is refused. They have to be made by the user the web
 * server runs as: the image's start-container makes the folder, and a
 * process running as root refuses to lock when storage belongs to another
 * user (wrongUserError()). A lock file that can't be opened for writing is
 * opened for reading, which is enough to lock it.
 */
class FolderLock
{
    /** @var array<string, array{0: resource, 1: int}> Locks this process holds, by lock file. */
    private static array $held = [];

    /**
     * Run $work while holding the locks of $folders. A lock this process
     * already holds is taken again without waiting.
     *
     * @template T
     * @param list<string> $folders
     * @param \Closure(): T $work
     * @return T
     */
    public static function hold(array $folders, \Closure $work): mixed
    {
        $locks = [];
        foreach ($folders as $folder) {
            $locks[self::lockPath($folder)] = self::name($folder);
        }
        ksort($locks, SORT_STRING);

        $taken = [];
        try {
            foreach ($locks as $path => $folder) {
                self::acquire($path, $folder);
                $taken[] = $path;
            }

            return $work();
        } finally {
            foreach (array_reverse($taken) as $path) {
                self::release($path);
            }
        }
    }

    /** The lock file of a folder. */
    public static function lockPath(string $folder): string
    {
        return self::directory() . '/folder-' . sha1(self::name($folder)) . '.lock';
    }

    /**
     * Why this process must not touch stored files, or null: it runs as root
     * and the storage folder belongs to another user, so the files it would
     * create (lock files, encrypted or decrypted files) would not be usable
     * by that user.
     */
    public static function wrongUserError(): ?string
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return null;
        }
        $owner = @fileowner(storage_path());
        if ($owner === false || $owner === 0) {
            return null;
        }
        $name = function_exists('posix_getpwuid') ? (posix_getpwuid($owner)['name'] ?? (string) $owner) : (string) $owner;

        return "Running as root, but the storage folder belongs to {$name}: run this as {$name} (docker compose exec -u {$name} app php artisan ...).";
    }

    /**
     * Remove the lock files of folders that no longer exist and that no one
     * holds. Returns how many were removed.
     */
    public static function removeUnused(): int
    {
        $removed = 0;
        foreach (glob(self::directory() . '/folder-*.lock') ?: [] as $path) {
            if (is_link($path) || isset(self::$held[$path])) {
                continue;
            }
            $folder = @file_get_contents($path);
            if (!is_string($folder) || $folder === '' || is_dir($folder)) {
                continue;
            }
            $handle = @fopen($path, 'r');
            if (!$handle) {
                continue;
            }
            if (flock($handle, LOCK_EX | LOCK_NB)) {
                if (self::isCurrent($path, $handle) && !is_dir($folder) && @unlink($path)) {
                    $removed++;
                }
                flock($handle, LOCK_UN);
            }
            fclose($handle);
        }

        return $removed;
    }

    private static function directory(): string
    {
        if ($error = self::wrongUserError()) {
            throw new RuntimeException($error);
        }
        $dir = storage_path('framework/locks');
        if (is_link($dir)) {
            throw new RuntimeException('Lock folder is a symbolic link: ' . $dir);
        }
        if (!is_dir($dir)) {
            self::withPrivateUmask(static fn () => @mkdir($dir, 0770, true));
            clearstatcache(true, $dir);
            if (is_link($dir) || !is_dir($dir)) {
                throw new RuntimeException('Cannot make the lock folder: ' . $dir);
            }
        }

        return $dir;
    }

    private static function name(string $folder): string
    {
        $real = realpath($folder);

        return $real !== false ? $real : rtrim($folder, '/');
    }

    private static function acquire(string $path, string $folder): void
    {
        if (isset(self::$held[$path])) {
            self::$held[$path][1]++;
            return;
        }

        // Until the lock is on the file that is at $path: removeUnused() may
        // have removed the one opened, before it was locked.
        while (true) {
            [$handle, $created] = self::open($path);
            if (!flock($handle, LOCK_EX)) {
                fclose($handle);
                throw new RuntimeException('Cannot lock: ' . $path);
            }
            if (self::isCurrent($path, $handle)) {
                break;
            }
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        if ($created && fwrite($handle, $folder) === strlen($folder)) {
            fflush($handle);
        }
        self::$held[$path] = [$handle, 1];
    }

    /**
     * Open the lock file at $path, creating it if there is none, never
     * through a symbolic link.
     *
     * @return array{0: resource, 1: bool} The handle, and whether it was created here.
     */
    private static function open(string $path): array
    {
        for ($try = 0; $try < 10; $try++) {
            if (is_link($path)) {
                throw new RuntimeException('Lock file is a symbolic link: ' . $path);
            }

            // 'x' fails on any existing name, a symbolic link included.
            $handle = self::withPrivateUmask(static fn () => @fopen($path, 'x'));
            if ($handle) {
                return [$handle, true];
            }

            $handle = @fopen($path, 'r+') ?: @fopen($path, 'r');
            if ($handle) {
                // Not a link swapped in between the check and the open.
                if (!self::isCurrent($path, $handle)) {
                    fclose($handle);
                    continue;
                }
                return [$handle, false];
            }
            // Removed between the two opens: try again.
        }

        throw new RuntimeException('Cannot open lock file: ' . $path);
    }

    /** Run $make with no permission for others (umask plus 0007). */
    private static function withPrivateUmask(\Closure $make): mixed
    {
        $umask = umask();
        umask($umask | 0007);
        try {
            return $make();
        } finally {
            umask($umask);
        }
    }

    /**
     * $path is, itself and not through a symbolic link, the file open as
     * $handle.
     *
     * @param resource $handle
     */
    private static function isCurrent(string $path, $handle): bool
    {
        clearstatcache(true, $path);
        $now = @lstat($path);
        $open = fstat($handle);

        return $now !== false && ($now['mode'] & 0170000) === 0100000
            && $now['ino'] === $open['ino'] && $now['dev'] === $open['dev'];
    }

    private static function release(string $path): void
    {
        if (--self::$held[$path][1] > 0) {
            return;
        }
        [$handle] = self::$held[$path];
        unset(self::$held[$path]);
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}
