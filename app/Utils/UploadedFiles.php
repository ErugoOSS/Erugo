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
    /**
     * Remove macOS metadata from a set of uploaded files. Folder uploads from a
     * Mac can include AppleDouble files ("._name") and .DS_Store. Sanitising
     * strips the leading "._", so "._icon.svg" turned into "icon.svg" and could
     * overwrite the real file with 4 KB of resource-fork data (#238).
     */
    public static function dropMacMetadata(Collection $files): Collection
    {
        return $files->reject(function (File $file) {
            $name = basename(str_replace('\\', '/', (string) ($file->original_name ?: $file->name)));
            if (!str_starts_with($name, '._') && $name !== '.DS_Store') {
                return false;
            }
            if ($file->temp_path) {
                $tempFile = storage_path('app/' . $file->temp_path);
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
            $suffix    = '-' . $i . ($ext === '' ? '' : '.' . $ext);
            $candidate = substr($base, 0, max(1, 255 - strlen($suffix))) . $suffix;
            if (!file_exists($dir . '/' . $candidate) && !is_link($dir . '/' . $candidate)) {
                return $candidate;
            }
        }
    }
}
