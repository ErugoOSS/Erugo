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
 *
 * A zip kept encrypted at rest by erugo-security is read the same way,
 * through ZipEntryReader instead of ZipArchive.
 */
class ShareDownloads
{
    public function __construct(private StorageEncryption $encryption)
    {
    }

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

        $folder = $share->folderPath();
        $zipPath = $share->zipPath();

        if ($files->count() === 1) {
            $file = $files[0];
            $path = PathGuard::singleShareFile($folder, $file->full_path, $file->name);
            if ($path) {
                return $this->readable($path) ? $this->filePlan($path, $this->downloadName($file->display_name), $file->type) : null;
            }

            if ($zipPath && StorageEncryption::isEncrypted($zipPath)) {
                return $this->encryptedZippedFilePlan($zipPath, $file);
            }

            return $zipPath ? $this->zippedFilePlan($zipPath, $file) : null;
        }

        $zipName = $this->downloadName($share->name ?? '', 'share') . '.zip';

        // The whole of a share that is still zipped: the zip is already there.
        if ($zipPath && $files->count() === $share->files->count()) {
            return $this->readable($zipPath) ? $this->filePlan($zipPath, $zipName, 'application/zip') : null;
        }

        $archive = null;
        $encryptedZip = null;
        if ($zipPath && StorageEncryption::isEncrypted($zipPath)) {
            $encryptedZip = $this->openEncryptedZip($zipPath);
        } elseif ($zipPath) {
            $archive = new \ZipArchive();
            if ($archive->open($zipPath) !== true) {
                $archive = null;
            }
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
                if (!$this->readable($path)) {
                    return null;
                }
                $stored = $this->storedEntry($path);
                $size = $stored['size'];
                $entry += $stored + [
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
            } elseif ($encryptedZip && ($zipEntry = $this->locateEncrypted($encryptedZip, $file)) !== null) {
                $entry += [
                    'open' => fn () => $this->encryptedZipEntryStream($zipPath, $encryptedZip, $zipEntry),
                    'size' => $zipEntry['size'],
                    'crc' => $zipEntry['crc'],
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
            'respond' => fn (Request $request, string $etag) => $this->zipResponse($request, $zip, $fileIds, $zipName, $etag),
        ];
    }

    /**
     * One stored file that isn't in a share (a liveshare file), sent as
     * itself. Range works whether or not it is encrypted at rest. Null,
     * logged, if it is encrypted and there is no key to read it with.
     *
     * @param string $path Already checked by the caller.
     */
    public function looseFileResponse(Request $request, string $path, string $name, ?string $type): ?Response
    {
        if (!$this->readable($path)) {
            return null;
        }

        return $this->fileResponse($request, $path, $name, $type, null);
    }

    /**
     * A zip of files that have no stored CRC32 (liveshare files), written as
     * it is sent. Each is hashed on its way out, so it can't resume. Null,
     * logged, if one of them is encrypted at rest and there is no key.
     *
     * @param list<array{path:string,name:string,mtime?:int}> $items Paths already checked by the caller.
     */
    public function looseZipResponse(Request $request, array $items, string $zipName): ?Response
    {
        $entries = [];
        $names = [];
        foreach ($items as $item) {
            if (!$this->readable($item['path'])) {
                return null;
            }
            $entries[] = [
                'name' => $this->uniqueName('', $this->safeSegment($item['name']), $names),
                'crc' => null,
                'mtime' => $item['mtime'] ?? 0,
            ] + $this->storedEntry($item['path']);
        }

        $zip = new StoredZip($entries);

        return $this->zipResponse($request, $zip, [], $zipName, '"' . $zip->fingerprint() . '"');
    }

    /**
     * A file on disk, sent as it is, decrypted on the way out if it is
     * encrypted at rest.
     */
    private function filePlan(string $path, string $name, ?string $type = null): array
    {
        return [
            'key' => 'file:' . $path . ':' . filesize($path) . ':' . filemtime($path),
            'name' => $name,
            'respond' => fn (Request $request, string $etag) => $this->fileResponse($request, $path, $name, $type, $etag),
        ];
    }

    /**
     * A stored file, plain or encrypted at rest, sent from a single open
     * handle: whether it is encrypted is read from that handle, so a file
     * encrypted or decrypted meanwhile (replaced by a new file) is still sent
     * as the content it had when it was opened. Answers a single Range only
     * when If-Range is absent or names this download (its ETag or its
     * Last-Modified date). Without an $etag, one is made from the file.
     */
    private function fileResponse(Request $request, string $path, string $name, ?string $type, ?string $etag): Response
    {
        $handle = @fopen($path, 'rb');
        if (!$handle) {
            abort(404);
        }

        $stat = fstat($handle);
        $etag ??= '"' . sha1('file:' . $path . ':' . $stat['size'] . ':' . $stat['mtime']) . '"';
        $lastModified = gmdate('D, d M Y H:i:s', $stat['mtime']) . ' GMT';

        $reader = null;
        try {
            if (fread($handle, strlen(StorageEncryption::MAGIC)) === StorageEncryption::MAGIC) {
                $reader = $this->encryption->open($path, $handle);
                $size = $reader->size();
            } else {
                $size = $stat['size'];
            }
        } catch (\Throwable $e) {
            fclose($handle);
            throw $e;
        }

        $close = static function () use ($reader, $handle): void {
            $reader?->close();
            if (is_resource($handle)) {
                fclose($handle);
            }
        };

        $start = 0;
        $end = $size - 1;
        $status = 200;

        $ifRange = $request->headers->get('If-Range');
        if ($size > 0 && ($ifRange === null || $ifRange === $etag || $ifRange === $lastModified)) {
            $range = DownloadResume::range($request, $size);
            if ($range === false) {
                $close();
                return response('', 416, ['Content-Range' => 'bytes */' . $size]);
            }
            if ($range !== null) {
                [$start, $end] = $range;
                $status = 206;
            }
        }

        $headers = [
            'Content-Type' => $type ?: 'application/octet-stream',
            'Content-Length' => $end - $start + 1,
            'Accept-Ranges' => 'bytes',
            'ETag' => $etag,
            'Last-Modified' => $lastModified,
            'X-Accel-Buffering' => 'no',
        ];
        if ($status === 206) {
            $headers['Content-Range'] = 'bytes ' . $start . '-' . $end . '/' . $size;
        }

        $chunks = $reader
            ? $reader->chunks($start, $end - $start + 1)
            : self::plainChunks($handle, $start, $end - $start + 1);

        $response = response()->streamDownload(function () use ($chunks, $close) {
            @set_time_limit(0);

            try {
                foreach ($chunks as $bytes) {
                    echo $bytes;
                    flush();
                    if (connection_aborted() === 1) {
                        break;
                    }
                }
            } catch (\Throwable $e) {
                // Stop short, as a zip does: the browser fails the download.
                Log::error('File download stopped: ' . $e->getMessage());
            } finally {
                $close();
            }
        }, $name, $headers);

        $response->setStatusCode($status);

        return $response;
    }

    /**
     * $length bytes of a plain file from $offset, in pieces of up to
     * CHUNK_SIZE. Throws if the file is shorter.
     *
     * @param resource $handle
     * @return \Generator<string>
     */
    private static function plainChunks($handle, int $offset, int $length): \Generator
    {
        if (fseek($handle, $offset) !== 0) {
            throw new \RuntimeException('Cannot seek in file');
        }
        for ($done = 0; $done < $length; $done += StorageEncryption::CHUNK_SIZE) {
            yield StorageEncryption::readExactly($handle, min(StorageEncryption::CHUNK_SIZE, $length - $done));
        }
    }

    /**
     * How StoredZip reads a file of a share: as it is when it is plain,
     * through a decrypting stream when it is encrypted at rest. The size is
     * the size of the content either way.
     *
     * Which one is decided when the file is opened, not now: a zip can take
     * long to send, and a plain file may be encrypted in the meantime.
     *
     * @return array{size:int,open:\Closure,seekable:bool}
     */
    private function storedEntry(string $path): array
    {
        return [
            'open' => fn () => $this->encryption->openStream($path),
            'seekable' => true,
            'size' => StorageEncryption::plainSize($path),
        ];
    }

    /**
     * False, and logged, for a file encrypted at rest that can't be read
     * because no STORAGE_ENCRYPTION_KEY is set.
     */
    private function readable(string $path): bool
    {
        if (StorageEncryption::isEncrypted($path) && !$this->encryption->hasKey()) {
            Log::error('Stored file is encrypted but STORAGE_ENCRYPTION_KEY is not set', ['path' => $path]);
            return false;
        }

        return true;
    }

    /** One file read out of a share's old zip. It can't resume. */
    private function zippedFilePlan(string $zipPath, File $file): ?array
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
            'respond' => static function (Request $request, string $etag) use ($archive, $entryName, $stat, $name, $file) {
                return response()->streamDownload(function () use ($archive, $entryName) {
                    $stream = $archive->getStream($entryName);
                    while ($stream && !feof($stream)) {
                        echo fread($stream, 65536);
                        flush();
                    }
                    if ($stream) {
                        fclose($stream);
                    }
                    $archive->close();
                }, $name, [
                    'Content-Type' => $file->type ?: 'application/octet-stream',
                    'Content-Length' => $stat['size'],
                    'Accept-Ranges' => 'none',
                    'X-Accel-Buffering' => 'no',
                ]);
            },
        ];
    }

    /** One file read out of a share's old zip that is encrypted at rest. It can't resume. */
    private function encryptedZippedFilePlan(string $zipPath, File $file): ?array
    {
        $zip = $this->openEncryptedZip($zipPath);
        $entry = $zip ? $this->locateEncrypted($zip, $file) : null;
        if ($entry === null) {
            return null;
        }

        $name = $this->downloadName($file->display_name);

        return [
            'key' => 'zipped:' . $zipPath . ':' . $entry['offset'] . ':' . $entry['crc'],
            'name' => $name,
            'respond' => static function (Request $request, string $etag) use ($zip, $entry, $name, $file) {
                return response()->streamDownload(function () use ($zip, $entry) {
                    try {
                        foreach ($zip->stream($entry) as $bytes) {
                            echo $bytes;
                            flush();
                            if (connection_aborted() === 1) {
                                break;
                            }
                        }
                    } catch (\Throwable $e) {
                        Log::error('File download stopped: ' . $e->getMessage());
                    }
                }, $name, [
                    'Content-Type' => $file->type ?: 'application/octet-stream',
                    'Content-Length' => $entry['size'],
                    'Accept-Ranges' => 'none',
                    'X-Accel-Buffering' => 'no',
                ]);
            },
        ];
    }

    /** A reader for a share's old zip encrypted at rest, or null (logged) if it can't be read. */
    private function openEncryptedZip(string $zipPath): ?ZipEntryReader
    {
        if (!$this->encryption->hasKey()) {
            Log::error('Share zip is encrypted but STORAGE_ENCRYPTION_KEY is not set', ['path' => $zipPath]);
            return null;
        }

        try {
            return new ZipEntryReader($this->encryption->open($zipPath));
        } catch (\Throwable $e) {
            Log::error('Could not open encrypted share zip', ['path' => $zipPath, 'error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Where a file sits in a share's old encrypted zip, or null. Same names
     * as locate().
     *
     * @return array{method: int, compressed: int, size: int, crc: int, offset: int}|null
     */
    private function locateEncrypted(ZipEntryReader $zip, File $file): ?array
    {
        try {
            return $zip->find($file->full_path ? trim($file->full_path, '/') . '/' . $file->name : $file->name)
                ?? $zip->find($file->name);
        } catch (\Throwable $e) {
            Log::error('Could not read encrypted share zip', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * A stream of one entry's content out of an encrypted zip: the
     * decrypting stream, moved to the entry's data and inflated on the way.
     * Not seekable.
     *
     * @return resource
     */
    private function encryptedZipEntryStream(string $zipPath, ZipEntryReader $zip, array $entry)
    {
        if ($entry['method'] !== 0 && $entry['method'] !== 8) {
            throw new \RuntimeException('Unsupported zip compression method ' . $entry['method']);
        }

        $stream = $this->encryption->openStream($zipPath);
        if (fseek($stream, $zip->dataOffset($entry)) !== 0) {
            fclose($stream);
            throw new \RuntimeException('Could not read encrypted share zip');
        }
        if ($entry['method'] === 8) {
            stream_filter_append($stream, 'zlib.inflate', STREAM_FILTER_READ, ['window' => -15]);
        }

        return $stream;
    }

    /**
     * A zip written as it is sent. With every CRC32 known it answers Range
     * requests; otherwise it goes out whole.
     */
    private function zipResponse(Request $request, StoredZip $zip, array $fileIds, string $name, string $etag): Response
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

        $response = response()->streamDownload(function () use ($zip, $fileIds, $start, $end) {
            @set_time_limit(0);

            try {
                $zip->send(
                    $start,
                    $end,
                    static function (string $bytes): void {
                        echo $bytes;
                        flush();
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
