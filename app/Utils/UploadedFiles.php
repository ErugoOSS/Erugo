<?php

namespace App\Utils;

use App\Models\File;
use Illuminate\Support\Collection;

/**
 * Placing finished uploads into a share folder. Shared by the web and the app
 * upload endpoints, so both handle colliding names and macOS metadata the same
 * way (#238).
 */
class UploadedFiles
{
    /** The first four bytes of an AppleDouble file. */
    private const APPLEDOUBLE_MAGIC = "\x00\x05\x16\x07";

    /**
     * Remove macOS metadata from a set of uploaded files. Folder uploads from a
     * Mac can include AppleDouble files ("._name") and .DS_Store. Sanitising
     * strips the leading "._", so "._icon.svg" turned into "icon.svg" and could
     * overwrite the real file with 4 KB of resource-fork data (#238).
     *
     * A "._" file is only dropped when it really is AppleDouble data, so an
     * ordinary file that happens to start with "._" is kept.
     */
    public static function dropMacMetadata(Collection $files): Collection
    {
        return $files->reject(function (File $file) {
            $name = basename(str_replace('\\', '/', (string) ($file->original_name ?: $file->name)));
            $tempFile = $file->temp_path ? storage_path('app/' . $file->temp_path) : null;
            $isMetadata = $name === '.DS_Store'
                || (str_starts_with($name, '._') && $tempFile !== null && self::isAppleDouble($tempFile));
            if (!$isMetadata) {
                return false;
            }
            if ($tempFile !== null) {
                foreach ([$tempFile, $tempFile . '.info'] as $path) {
                    if (is_file($path)) {
                        unlink($path);
                    }
                }
            }
            $file->delete();
            return true;
        })->values();
    }

    /** Whether $path starts with the AppleDouble magic. Unreadable or short files are not. */
    private static function isAppleDouble(string $path): bool
    {
        if (!is_file($path)) {
            return false;
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        $magic = fread($handle, 4);
        fclose($handle);
        return $magic === self::APPLEDOUBLE_MAGIC;
    }

    /**
     * $name if nothing exists at $dir/$name yet, otherwise "name-1.ext",
     * "name-2.ext", … Sanitised names can already be 255 bytes long (the usual
     * filesystem limit, and a common reason for two names to collide), so the
     * base is shortened to keep the suffixed name within it.
     */
    public static function freeFilename(string $dir, string $name): string
    {
        if (!file_exists($dir . '/' . $name) && !is_link($dir . '/' . $name)) {
            return $name;
        }
        $ext  = pathinfo($name, PATHINFO_EXTENSION);
        $base = $ext === '' ? $name : substr($name, 0, -strlen($ext) - 1);
        for ($i = 1; ; $i++) {
            $stem   = $base;
            $suffix = '-' . $i . ($ext === '' ? '' : '.' . $ext);
            if (strlen($suffix) > 254) {
                // An extension this long leaves no room: number the whole name.
                $stem   = $name;
                $suffix = '-' . $i;
            }
            $candidate = substr($stem, 0, 255 - strlen($suffix)) . $suffix;
            if (!file_exists($dir . '/' . $candidate) && !is_link($dir . '/' . $candidate)) {
                return $candidate;
            }
        }
    }
}
