<?php

namespace App\Settings;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Where the uploaded logo lives. Every page asks for /images/logo.png. A PNG
 * logo is stored there. An SVG logo is stored as images/logo.svg, and Caddy
 * serves that file for /images/logo.png when it exists (see the Caddyfile),
 * so it goes out as image/svg+xml with the SVG Content-Security-Policy.
 *
 * Before 0.4.0 an SVG logo was written to logo.png, served as image/png and
 * never drawn. The 2026_12_03 migration moves those to logo.svg.
 */
class LogoStorage
{
    public const PNG = 'images/logo.png';
    public const SVG = 'images/logo.svg';
    public const DEFAULT = 'images/_default-logo.png';
    // The app API's PNG copy of an SVG logo.
    public const PNG_CACHE = 'cache/logo.png';

    public static function store(UploadedFile $file): bool
    {
        $disk = Storage::disk('public');
        $contents = file_get_contents($file->getRealPath());

        $disk->delete(self::PNG_CACHE);

        if (self::isSvg($file->getMimeType(), $contents)) {
            return $disk->put(self::SVG, $contents);
        }

        if (!$disk->put(self::PNG, $contents)) {
            return false;
        }
        $disk->delete(self::SVG);

        return true;
    }

    public static function reset(): void
    {
        $disk = Storage::disk('public');
        $disk->put(self::PNG, $disk->get(self::DEFAULT));
        $disk->delete([self::SVG, self::PNG_CACHE]);
    }

    /**
     * The stored logo's path and type: the SVG if there is one, else the PNG,
     * else the default. Null if none exists.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function current(): ?array
    {
        $disk = Storage::disk('public');
        foreach ([[self::SVG, 'image/svg+xml'], [self::PNG, 'image/png'], [self::DEFAULT, 'image/png']] as [$path, $type]) {
            if ($disk->exists($path)) {
                return [$disk->path($path), $type];
            }
        }

        return null;
    }

    public static function isSvg(?string $mime, string $contents): bool
    {
        if ($mime === 'image/svg+xml') {
            return true;
        }

        // finfo sometimes calls an SVG text/xml or text/plain.
        $head = ltrim(substr($contents, 0, 1024));

        return (bool) preg_match('/^(<\?xml[^>]*>\s*)?(<!--.*?-->\s*)*(<!DOCTYPE svg[^>]*>\s*)?<svg[\s>]/is', $head);
    }
}
