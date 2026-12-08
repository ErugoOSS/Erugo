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
 * and never removed (removing a lock file that someone may be opening is
 * not safe); they are empty.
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
        $paths = array_values(array_unique(array_map([self::class, 'lockPath'], $folders)));
        sort($paths, SORT_STRING);

        $taken = [];
        try {
            foreach ($paths as $path) {
                self::acquire($path);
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
        $dir = storage_path('framework/locks');
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $real = realpath($folder);

        return $dir . '/folder-' . sha1($real !== false ? $real : rtrim($folder, '/')) . '.lock';
    }

    private static function acquire(string $path): void
    {
        if (isset(self::$held[$path])) {
            self::$held[$path][1]++;
            return;
        }

        $handle = @fopen($path, 'c');
        if (!$handle) {
            throw new RuntimeException('Cannot open lock file: ' . $path);
        }
        if (!flock($handle, LOCK_EX)) {
            fclose($handle);
            throw new RuntimeException('Cannot lock: ' . $path);
        }
        self::$held[$path] = [$handle, 1];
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
