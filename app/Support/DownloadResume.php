<?php

namespace App\Support;

use App\Models\Share;
use Illuminate\Http\Request;

/**
 * Lets a broken download carry on without counting as a second download.
 *
 * A download goes out with an ETag that is really a signed ticket: it names
 * the share, what was being sent and the download record it belongs to. When
 * a browser resumes, it sends that ETag back in If-Range together with the
 * Range it still needs. A good ticket means "this is the rest of a download
 * already counted", so the request skips the download limit and isn't counted
 * again.
 *
 * The ticket stops working after a day, and straight away if what it was
 * for has changed (a file added to the share, say). Then the request is
 * treated as a new download and gets the whole thing.
 */
class DownloadResume
{
    private const SECONDS = 86400;

    /** The ETag to send with a newly counted download. */
    public static function etag(Share $share, string $content, int $downloadId): string
    {
        $expires = time() + self::SECONDS;
        $content = self::contentKey($content);

        return '"' . implode('-', [$content, $downloadId, $expires, self::sign($share, $content, $downloadId, $expires)]) . '"';
    }

    /**
     * The ETag of the download this request carries on, or null if it should
     * be treated as a new one.
     */
    public static function resumedEtag(Request $request, Share $share, string $content): ?string
    {
        $etag = (string) $request->headers->get('If-Range', '');
        $range = self::rangeStart($request);
        if ($etag === '' || $range === null || $range === 0) {
            return null;
        }

        $parts = explode('-', trim($etag, '"'));
        if (count($parts) !== 4) {
            return null;
        }
        [$key, $downloadId, $expires, $signature] = $parts;

        if (!ctype_digit($downloadId) || !ctype_digit($expires) || (int) $expires < time()) {
            return null;
        }
        if (!hash_equals(self::contentKey($content), $key)) {
            return null;
        }
        if (!hash_equals(self::sign($share, $key, (int) $downloadId, (int) $expires), $signature)) {
            return null;
        }

        return $etag;
    }

    /**
     * Where a single "bytes=" range starts, or null if there is no usable
     * Range header. A suffix range (the last N bytes) counts as not starting
     * at the beginning.
     */
    public static function rangeStart(Request $request): ?int
    {
        if (!preg_match('/^bytes=(\d*)-(\d*)$/', trim((string) $request->headers->get('Range', '')), $m)) {
            return null;
        }
        if ($m[1] === '') {
            return $m[2] === '' ? null : PHP_INT_MAX;
        }

        return (int) $m[1];
    }

    /**
     * The first and last byte asked for out of $size, or null if there is no
     * usable Range header. False if the range lies outside the content.
     *
     * @return array{0:int,1:int}|false|null
     */
    public static function range(Request $request, int $size): array|false|null
    {
        if (!preg_match('/^bytes=(\d*)-(\d*)$/', trim((string) $request->headers->get('Range', '')), $m)) {
            return null;
        }
        if ($m[1] === '' && $m[2] === '') {
            return null;
        }

        if ($m[1] === '') {
            $start = max(0, $size - (int) $m[2]);
            $end = $size - 1;
        } else {
            $start = (int) $m[1];
            $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
        }

        if ($start > $end || $start >= $size) {
            return false;
        }

        return [$start, $end];
    }

    private static function contentKey(string $content): string
    {
        return substr(sha1($content), 0, 16);
    }

    private static function sign(Share $share, string $contentKey, int $downloadId, int $expires): string
    {
        return substr(hash_hmac(
            'sha256',
            'download-resume|' . $share->id . '|' . $contentKey . '|' . $downloadId . '|' . $expires,
            config('app.key')
        ), 0, 32);
    }
}
