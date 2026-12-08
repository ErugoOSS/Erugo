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
 * A command run as root may create the folder or a lock file: they are
 * made readable and writable by all (storage itself is not open to
 * others), and a lock file that can't be opened for writing is opened for
 * reading, which is enough to lock it, so the web server's user can still
 * use them.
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
     * Remove the lock files of folders that no longer exist and that no one
     * holds. Returns how many were removed.
     */
    public static function removeUnused(): int
    {
        $removed = 0;
        foreach (glob(self::directory() . '/folder-*.lock') ?: [] as $path) {
            $folder = @file_get_contents($path);
            if (!is_string($folder) || $folder === '' || is_dir($folder) || isset(self::$held[$path])) {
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
        $dir = storage_path('framework/locks');
        if (!is_dir($dir) && @mkdir($dir, 0777, true)) {
            @chmod($dir, 0777);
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
            $handle = @fopen($path, 'c') ?: @fopen($path, 'r');
            if (!$handle) {
                throw new RuntimeException('Cannot open lock file: ' . $path);
            }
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

        if (fstat($handle)['size'] === 0 && @fwrite($handle, $folder) === strlen($folder)) {
            fflush($handle);
            @chmod($path, 0666);
        }
        self::$held[$path] = [$handle, 1];
    }

    /** @param resource $handle */
    private static function isCurrent(string $path, $handle): bool
    {
        clearstatcache(true, $path);
        $now = @stat($path);
        $open = fstat($handle);

        return $now !== false && $now['ino'] === $open['ino'] && $now['dev'] === $open['dev'];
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
