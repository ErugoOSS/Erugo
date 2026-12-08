<?php

namespace App\Services;

use App\Models\File;
use App\Models\Share;
use App\Support\DownloadResume;
use App\Support\StoredZip;
use App\Utils\PathGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Works out how to send some or all of a share's files, and sends them.
 *
 * One file goes out as itself. Several go out as a zip that is written as it
 * is sent (see StoredZip), so nothing is zipped ahead of time and any subset
 * of a share can be downloaded.
 *
 * Shares made before that change were zipped at upload and only the zip was
 * kept. Until ConvertZippedShares has unpacked one of those, its files are
 * read out of the old zip instead: the whole share is the old zip as it
 * stands, and one file or a selection is pulled out of it on the way.
 */
class ShareDownloads
{
    /**
     * Decide what to send for these files of a share. Returns null if any of
     * them can't be found on disk or in the share's old zip.
     *
     * The result has:
     *   key      Changes whenever the bytes that would be sent change.
     *   name     File name for the download.
     *   respond  Builds the response, given the request and an ETag.
     *
     * @param Collection<int, File> $files
     * @return array{key:string,name:string,respond:\Closure(Request,string):Response}|null
     */
    public function plan(Share $share, Collection $files): ?array
    {
        $files = $files->sortBy('id')->values();
        if ($files->isEmpty()) {
            return null;
        }

        $rate = max(0, (int) $share->download_speed_limit_kbps) * 125;
        $limiterKey = 'share:' . $share->id;
        $folder = $share->folderPath();
        $zipPath = $share->zipPath();

        if ($files->count() === 1) {
            $file = $files[0];
            $path = PathGuard::singleShareFile($folder, $file->full_path, $file->name);
            if ($path) {
                return $this->filePlan($path, $this->downloadName($file->display_name), $rate, $limiterKey);
            }

            return $zipPath ? $this->zippedFilePlan($zipPath, $file, $rate, $limiterKey) : null;
        }

        $zipName = $this->downloadName($share->name ?? '', 'share') . '.zip';

        // The whole of a share that is still zipped: the zip is already there.
        if ($zipPath && $files->count() === $share->files->count()) {
            return $this->filePlan($zipPath, $zipName, $rate, $limiterKey);
        }

        $archive = $zipPath ? new \ZipArchive() : null;
        if ($archive && $archive->open($zipPath) !== true) {
            $archive = null;
        }

        $entries = [];
        $names = [];
        foreach ($files as $file) {
            $entry = [
                'name' => $this->entryName($file, $names),
                'mtime' => $file->created_at ? $file->created_at->getTimestamp() : 0,
            ];

            $path = PathGuard::singleShareFile($folder, $file->full_path, $file->name);
            if ($path) {
                $size = filesize($path);
                $entry += [
                    'path' => $path,
                    'size' => $size,
                    // A CRC32 that was worked out for a file of another size
                    // isn't this file's.
                    'crc' => $file->crc32 !== null && $size === (int) $file->size ? (int) $file->crc32 : null,
                ];
            } elseif ($archive && ($index = $this->locate($archive, $file)) !== null) {
                $stat = $archive->statIndex($index);
                $name = $archive->getNameIndex($index);
                $entry += [
                    'open' => static fn () => $archive->getStream($name),
                    'size' => (int) $stat['size'],
                    'crc' => (int) $stat['crc'],
                ];
            } else {
                Log::warning('Share file missing from disk', ['share_id' => $share->id, 'file_id' => $file->id]);
                return null;
            }

            $entries[] = $entry;
        }

        $zip = new StoredZip($entries);
        $fileIds = $files->pluck('id')->all();

        return [
            'key' => 'zip:' . $zip->fingerprint(),
            'name' => $zipName,
            'respond' => fn (Request $request, string $etag) => $this->zipResponse($request, $zip, $fileIds, $zipName, $etag, $rate, $limiterKey),
        ];
    }

    /**
     * A zip of files that have no stored CRC32 (liveshare files), written as
     * it is sent. Each is hashed on its way out, so it can't resume.
     *
     * @param list<array{path:string,name:string,mtime?:int}> $items Paths already checked by the caller.
     */
    public function looseZipResponse(Request $request, array $items, string $zipName): Response
    {
        $entries = [];
        $names = [];
        foreach ($items as $item) {
            $entries[] = [
                'name' => $this->uniqueName('', $this->safeSegment($item['name']), $names),
                'path' => $item['path'],
                'size' => filesize($item['path']),
                'crc' => null,
                'mtime' => $item['mtime'] ?? 0,
            ];
        }

        $zip = new StoredZip($entries);

        return $this->zipResponse($request, $zip, [], $zipName, '"' . $zip->fingerprint() . '"');
    }

    /** A file on disk, sent as it is. Symfony's file response handles Range. */
    private function filePlan(string $path, string $name, int $rate, string $limiterKey): array
    {
        return [
            'key' => 'file:' . $path . ':' . filesize($path) . ':' . filemtime($path),
            'name' => $name,
            'respond' => static function (Request $request, string $etag) use ($path, $name, $rate, $limiterKey) {
                if ($rate > 0) {
                    return app(BandwidthLimiter::class)->fileResponse($path, $name, $rate, $limiterKey, null, $etag);
                }
                $response = response()->download($path, $name);
                $response->headers->set('ETag', $etag);

                return $response;
            },
        ];
    }

    /** One file read out of a share's old zip. It can't resume. */
    private function zippedFilePlan(string $zipPath, File $file, int $rate, string $limiterKey): ?array
    {
        $archive = new \ZipArchive();
        if ($archive->open($zipPath) !== true) {
            return null;
        }
        $index = $this->locate($archive, $file);
        if ($index === null) {
            $archive->close();
            return null;
        }

        $stat = $archive->statIndex($index);
        $entryName = $archive->getNameIndex($index);
        $name = $this->downloadName($file->display_name);

        return [
            'key' => 'zipped:' . $zipPath . ':' . $index . ':' . $stat['crc'],
            'name' => $name,
            'respond' => static function (Request $request, string $etag) use ($archive, $entryName, $stat, $name, $file, $rate, $limiterKey) {
                $headers = [
                    'Content-Type' => $file->type ?: 'application/octet-stream',
                    'Content-Length' => $stat['size'],
                    'Accept-Ranges' => 'none',
                    'X-Accel-Buffering' => 'no',
                ];
                if ($rate > 0) $headers += ['X-Erugo-Bandwidth-Limit' => (string) $rate, 'Cache-Control' => 'private, no-store, no-transform'];
                return response()->streamDownload(function () use ($archive, $entryName, $rate, $limiterKey) {
                    @set_time_limit(0);
                    $stream = $archive->getStream($entryName);
                    while ($stream && !feof($stream)) {
                        if (connection_aborted()) break;
                        $bytes = fread($stream, 65536);
                        if ($bytes === false || $bytes === '') break;
                        app(BandwidthLimiter::class)->emit($bytes, $limiterKey, $rate);
                    }
                    if ($stream) {
                        fclose($stream);
                    }
                    $archive->close();
                }, $name, $headers);
            },
        ];
    }

    /**
     * A zip written as it is sent. With every CRC32 known it answers Range
     * requests; otherwise it goes out whole.
     */
    private function zipResponse(Request $request, StoredZip $zip, array $fileIds, string $name, string $etag, int $rate = 0, string $limiterKey = ''): Response
    {
        $size = $zip->size();
        $start = 0;
        $end = $size - 1;
        $status = 200;

        // If-Range that doesn't name this exact download means "start over".
        $ifRange = $request->headers->get('If-Range');
        if ($zip->resumable() && ($ifRange === null || $ifRange === $etag)) {
            $range = DownloadResume::range($request, $size);
            if ($range === false) {
                return response('', 416, ['Content-Range' => 'bytes */' . $size]);
            }
            if ($range !== null) {
                [$start, $end] = $range;
                $status = 206;
            }
        }

        $headers = [
            'Content-Type' => 'application/zip',
            'Content-Length' => $end - $start + 1,
            'Accept-Ranges' => $zip->resumable() ? 'bytes' : 'none',
            'ETag' => $etag,
            // Send it as it's written: a proxy that buffers would hold the
            // whole zip before passing any of it on.
            'X-Accel-Buffering' => 'no',
        ];
        if ($status === 206) {
            $headers['Content-Range'] = 'bytes ' . $start . '-' . $end . '/' . $size;
        }

        if ($rate > 0) $headers += ['X-Erugo-Bandwidth-Limit' => (string) $rate, 'Cache-Control' => 'private, no-store, no-transform'];
        $response = response()->streamDownload(function () use ($zip, $fileIds, $start, $end, $rate, $limiterKey) {
            @set_time_limit(0);

            try {
                $zip->send(
                    $start,
                    $end,
                    static function (string $bytes) use ($rate, $limiterKey): void {
                        app(BandwidthLimiter::class)->emit($bytes, $limiterKey, $rate);
                    },
                    static fn (): bool => connection_aborted() === 1
                );
            } catch (\Throwable $e) {
                // The headers have gone, so all that's left is to stop short.
                // The browser sees fewer bytes than promised and fails the
                // download instead of saving a broken zip.
                Log::error('Zip download stopped: ' . $e->getMessage());
                return;
            }

            // CRC32s worked out on the way are kept, so the next download of
            // these files can resume.
            foreach ($zip->computedCrcs() as $index => $crc) {
                if (isset($fileIds[$index])) {
                    File::whereKey($fileIds[$index])->whereNull('crc32')->update(['crc32' => $crc]);
                }
            }
        }, $name, $headers);

        $response->setStatusCode($status);

        return $response;
    }

    /** Where a file sits in a share's old zip, or null. */
    private function locate(\ZipArchive $archive, File $file): ?int
    {
        $index = $archive->locateName($file->full_path ? trim($file->full_path, '/') . '/' . $file->name : $file->name);
        if ($index === false) {
            $index = $archive->locateName($file->name);
        }

        return $index === false ? null : $index;
    }

    /**
     * A file's path inside the zip: its folder and the name it was uploaded
     * with, made safe to unpack anywhere and different from every name
     * already in $taken.
     */
    private function entryName(File $file, array &$taken): string
    {
        $segments = [];
        foreach (explode('/', (string) $file->full_path) as $segment) {
            if ($segment !== '') {
                $segments[] = $this->safeSegment($segment);
            }
        }
        $filename = $this->safeSegment((string) $file->display_name);

        return $this->uniqueName($segments ? implode('/', $segments) . '/' : '', $filename, $taken);
    }

    /** $folder . $filename, with " (2)" and so on added if that name is in $taken. Case is ignored. */
    private function uniqueName(string $folder, string $filename, array &$taken): string
    {
        $extension = pathinfo($filename, PATHINFO_EXTENSION);
        $stem = $extension !== '' ? substr($filename, 0, -strlen($extension) - 1) : $filename;
        if ($stem === '') {
            $stem = $filename;
            $extension = '';
        }

        $name = $folder . $filename;
        for ($n = 2; isset($taken[mb_strtolower($name)]); $n++) {
            $name = $folder . $stem . ' (' . $n . ')' . ($extension !== '' ? '.' . $extension : '');
        }
        $taken[mb_strtolower($name)] = true;

        return $name;
    }

    /** One folder or file name with nothing in it that an unzip tool or Windows would trip over. */
    private function safeSegment(string $segment): string
    {
        $segment = mb_scrub($segment, 'UTF-8');
        $segment = preg_replace('/[\x00-\x1F\x7F]/u', '', $segment) ?? '';
        $segment = str_replace(['/', '\\', '<', '>', ':', '"', '|', '?', '*'], '_', $segment);
        $segment = trim($segment);
        $segment = rtrim($segment, '. ');

        if ($segment === '' || $segment === '.' || $segment === '..') {
            return '_';
        }

        // Leave room in the 255 bytes most filesystems allow for a " (2)".
        while (strlen($segment) > 240) {
            $segment = mb_substr($segment, 0, mb_strlen($segment) - 1);
        }

        return $segment;
    }

    /**
     * Symfony's Content-Disposition filename cannot contain "/" or "\".
     * Also strip basic header-breaking characters.
     */
    public function downloadName(string $filename, string $fallback = 'download'): string
    {
        $sanitized = str_replace(['/', '\\'], '-', $filename);
        $sanitized = str_replace(["\r", "\n"], '', $sanitized);
        $sanitized = trim($sanitized);

        return $sanitized !== '' ? $sanitized : $fallback;
    }
}
