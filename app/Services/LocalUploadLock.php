<?php
namespace App\Services;

/** A crash releases an OS lock immediately. All workers in the supported
 * single-container deployment share this private storage directory. Never
 * unlink a lock file while another process could hold its inode. */
final class LocalUploadLock
{
    public static function acquire(string $key): mixed
    {
        $dir = storage_path('app/private/finalization-locks');
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create finalization lock directory');
        }
        $handle = fopen($dir . '/' . hash('sha256', $key), 'c');
        if (!$handle) throw new \RuntimeException('Cannot open finalization lock');
        if (!flock($handle, LOCK_EX | LOCK_NB)) { fclose($handle); return null; }
        return $handle;
    }
    public static function release($handle): void
    {
        if (is_resource($handle)) { flock($handle, LOCK_UN); fclose($handle); }
    }
}
