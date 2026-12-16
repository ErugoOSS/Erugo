<?php

namespace App\Support;

/**
 * Temp folders, outside the storage folder, where the content of a file
 * encrypted at rest is decrypted for a tool that needs a path: thumbnail
 * converters (erugo_thumb_*) and image size readers for auto-tagging
 * (erugo_tag_*).
 *
 * Only this user can read them, and each is removed as soon as its work is
 * done. One that a crash left behind is removed by removeStale(), run
 * hourly and when the container starts. Files larger than maxPlainSize() are
 * not decrypted into one: they get no thumbnail or orientation tag.
 */
class WorkFolders
{
    public const THUMBNAIL = 'erugo_thumb_';
    public const TAGGING = 'erugo_tag_';

    /** Older than this, a work folder is no longer in use. */
    private const STALE_AFTER = 3600;

    /** A new work folder, or null if it can't be made. */
    public static function make(string $prefix): ?string
    {
        $dir = sys_get_temp_dir() . '/' . $prefix . bin2hex(random_bytes(8));

        return @mkdir($dir, 0700) ? $dir : null;
    }

    /** Remove a work folder and everything in it. */
    public static function remove(string $dir): void
    {
        if (is_link($dir) || is_file($dir)) {
            @unlink($dir);
            return;
        }
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $name) {
            self::remove($dir . '/' . $name);
        }
        @rmdir($dir);
    }

    /** The largest content, in bytes, that is decrypted into a work folder. */
    public static function maxPlainSize(): int
    {
        return (int) config('app.storage_encryption_temp_max_size');
    }

    /**
     * Remove the work folders last changed more than an hour ago. Returns
     * how many were removed.
     */
    public static function removeStale(): int
    {
        $removed = 0;
        foreach ([self::THUMBNAIL, self::TAGGING] as $prefix) {
            foreach (glob(sys_get_temp_dir() . '/' . $prefix . '*', GLOB_ONLYDIR) ?: [] as $dir) {
                if (!is_link($dir) && (int) @filemtime($dir) < time() - self::STALE_AFTER) {
                    self::remove($dir);
                    $removed++;
                }
            }
        }

        return $removed;
    }
}
