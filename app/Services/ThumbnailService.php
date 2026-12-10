<?php

namespace App\Services;

use App\Models\File;
use App\Models\Share;
use App\Support\WorkFolders;
use App\Utils\PathGuard;
use Illuminate\Support\Facades\Log;
use Intervention\Image\ImageManager;
use Intervention\Image\Drivers\Imagick\Driver;

class ThumbnailService
{
    public const THUMB_IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif'];
    public const THUMB_HEIC_TYPES = ['image/heic', 'image/heif'];
    public const THUMB_HEIC_EXTENSIONS = ['heic', 'heif'];
    public const THUMB_VIDEO_TYPES = ['video/mp4', 'video/webm', 'video/quicktime'];
    public const THUMB_AUDIO_TYPES = ['audio/mpeg', 'audio/mp4', 'audio/x-m4a', 'audio/x-m4b', 'audio/aac', 'audio/flac', 'audio/ogg'];
    // Audio extensions to check when MIME type is generic (application/octet-stream)
    public const THUMB_AUDIO_EXTENSIONS = ['mp3', 'm4a', 'm4b', 'aac', 'flac', 'ogg'];
    public const THUMB_EPUB_TYPES = ['application/epub+zip'];
    public const THUMB_EPUB_EXTENSIONS = ['epub'];
    public const THUMB_PDF_TYPES = ['application/pdf'];
    public const THUMB_PDF_EXTENSIONS = ['pdf'];
    public const THUMB_DNG_TYPES = ['image/x-adobe-dng', 'image/dng'];
    public const THUMB_DNG_EXTENSIONS = ['dng'];
    public const THUMB_PSD_TYPES = ['image/vnd.adobe.photoshop', 'image/x-photoshop', 'image/psd'];
    public const THUMB_PSD_EXTENSIONS = ['psd', 'psb'];

    // Thumbnail size presets (width in pixels)
    public const THUMB_SIZES = [
        'small' => 200,
        'medium' => 600,
        'large' => 1200,
    ];

    // How long a file that couldn't be converted is left alone
    private const FAILED_RETRY_SECONDS = 3600;

    /**
     * Resolve a size name to a pixel width.
     * Returns the default (small) width for unrecognised values.
     */
    public function resolveWidth(string $size = 'small'): int
    {
        return self::THUMB_SIZES[$size] ?? self::THUMB_SIZES['small'];
    }

    /**
     * Build the cache filename for a given file ID and size.
     * "small" maps to "{id}.webp" for backward compatibility with existing caches.
     */
    public function thumbCacheFilename(int $fileId, string $size = 'small'): string
    {
        if ($size === 'small' || !isset(self::THUMB_SIZES[$size])) {
            return $fileId . '.webp';
        }

        return $fileId . '_' . $size . '.webp';
    }

    /**
     * Check if a file type supports thumbnail generation.
     */
    public function canGenerateThumbnail(?string $mimeType, ?string $filename = null): bool
    {
        if (!$mimeType) {
            return false;
        }

        if (in_array($mimeType, self::THUMB_IMAGE_TYPES) || in_array($mimeType, self::THUMB_VIDEO_TYPES) || in_array($mimeType, self::THUMB_HEIC_TYPES)) {
            return true;
        }

        if (in_array($mimeType, self::THUMB_AUDIO_TYPES)) {
            return true;
        }

        if (in_array($mimeType, self::THUMB_EPUB_TYPES)) {
            return true;
        }

        if (in_array($mimeType, self::THUMB_PDF_TYPES)) {
            return true;
        }

        if (in_array($mimeType, self::THUMB_DNG_TYPES)) {
            return true;
        }

        if (in_array($mimeType, self::THUMB_PSD_TYPES)) {
            return true;
        }

        // Check extension for files with generic MIME type
        if ($mimeType === 'application/octet-stream' && $filename) {
            $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            if (in_array($ext, self::THUMB_HEIC_EXTENSIONS) || in_array($ext, self::THUMB_AUDIO_EXTENSIONS) || in_array($ext, self::THUMB_EPUB_EXTENSIONS) || in_array($ext, self::THUMB_PDF_EXTENSIONS) || in_array($ext, self::THUMB_DNG_EXTENSIONS) || in_array($ext, self::THUMB_PSD_EXTENSIONS)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if a file is a HEIC/HEIF file (by MIME type or extension).
     */
    public function isHeicFile(?string $mimeType, ?string $filename = null): bool
    {
        if (in_array($mimeType, self::THUMB_HEIC_TYPES)) {
            return true;
        }

        if ($mimeType === 'application/octet-stream' && $filename) {
            $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            return in_array($ext, self::THUMB_HEIC_EXTENSIONS);
        }

        return false;
    }

    /**
     * Check if a file is an audio file (by MIME type or extension).
     */
    public function isAudioFile(?string $mimeType, ?string $filename = null): bool
    {
        if (in_array($mimeType, self::THUMB_AUDIO_TYPES)) {
            return true;
        }

        if ($mimeType === 'application/octet-stream' && $filename) {
            $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            return in_array($ext, self::THUMB_AUDIO_EXTENSIONS);
        }

        return false;
    }

    /**
     * Check if a file is an EPUB file (by MIME type or extension).
     */
    public function isEpubFile(?string $mimeType, ?string $filename = null): bool
    {
        if (in_array($mimeType, self::THUMB_EPUB_TYPES)) {
            return true;
        }

        if ($mimeType === 'application/octet-stream' && $filename) {
            $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            return in_array($ext, self::THUMB_EPUB_EXTENSIONS);
        }

        return false;
    }

    /**
     * Check if a file is a PDF file (by MIME type or extension).
     */
    public function isPdfFile(?string $mimeType, ?string $filename = null): bool
    {
        if (in_array($mimeType, self::THUMB_PDF_TYPES)) {
            return true;
        }

        if ($mimeType === 'application/octet-stream' && $filename) {
            $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            return in_array($ext, self::THUMB_PDF_EXTENSIONS);
        }

        return false;
    }

    /**
     * Check if a file is a DNG file (by MIME type or extension).
     */
    public function isDngFile(?string $mimeType, ?string $filename = null): bool
    {
        if (in_array($mimeType, self::THUMB_DNG_TYPES)) {
            return true;
        }

        if ($mimeType === 'application/octet-stream' && $filename) {
            $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            return in_array($ext, self::THUMB_DNG_EXTENSIONS);
        }

        return false;
    }

    /**
     * Check if a file is a PSD file (by MIME type or extension).
     */
    public function isPsdFile(?string $mimeType, ?string $filename = null): bool
    {
        if (in_array($mimeType, self::THUMB_PSD_TYPES)) {
            return true;
        }

        if ($mimeType === 'application/octet-stream' && $filename) {
            $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            return in_array($ext, self::THUMB_PSD_EXTENSIONS);
        }

        return false;
    }

    /**
     * Generate a thumbnail from a source file path.
     * Returns true if the thumbnail was successfully generated.
     *
     * @param int $width Target width in pixels (default 200 for backward compatibility)
     */
    public function generateThumbnailFromPath(string $sourcePath, string $thumbPath, string $mimeType, string $filename, int $width = 200): bool
    {
        if (!$this->canGenerateThumbnail($mimeType, $filename)) {
            return false;
        }

        // Some files aren't what their name says: iPhones hand out plain
        // JPEGs named .DNG, for one. Go by the contents when they're an
        // ordinary image.
        $actualType = @mime_content_type($sourcePath) ?: null;
        if ($actualType !== $mimeType && in_array($actualType, self::THUMB_IMAGE_TYPES)) {
            // Read from the bytes, not the path: given a path, ImageMagick
            // picks its decoder from the extension, and some builds then try
            // to open the JPEG as a raw photo and fail.
            $image = (new ImageManager(new Driver()))->read(file_get_contents($sourcePath));
            file_put_contents($thumbPath, $image->scale(width: $width)->toWebp(80));

            return file_exists($thumbPath);
        }

        $isHeic = $this->isHeicFile($mimeType, $filename);
        $isVideo = in_array($mimeType, self::THUMB_VIDEO_TYPES);
        $isAudio = $this->isAudioFile($mimeType, $filename);
        $isEpub = $this->isEpubFile($mimeType, $filename);
        $isPdf = $this->isPdfFile($mimeType, $filename);
        $isDng = $this->isDngFile($mimeType, $filename);
        $isPsd = $this->isPsdFile($mimeType, $filename);

        if ($isHeic) {
            $this->generateHeicThumbnail($sourcePath, $thumbPath, $width);
        } elseif ($isVideo) {
            $this->generateVideoThumbnail($sourcePath, $thumbPath, $width);
        } elseif ($isAudio) {
            $this->generateAudioThumbnail($sourcePath, $thumbPath, $width);
        } elseif ($isEpub) {
            $this->generateEpubThumbnail($sourcePath, $thumbPath, $width);
        } elseif ($isPdf) {
            $this->generatePdfThumbnail($sourcePath, $thumbPath, $width);
        } elseif ($isDng) {
            $this->generateDngThumbnail($sourcePath, $thumbPath, $width);
        } elseif ($isPsd) {
            $this->generatePsdThumbnail($sourcePath, $thumbPath, $width);
        } else {
            $this->generateImageThumbnail($sourcePath, $thumbPath, $width);
        }

        return file_exists($thumbPath);
    }

    /**
     * Path of the cached thumbnail for a file in a share, making it first if
     * needed. Returns null if the type isn't supported, the source can't be
     * found or the thumbnail can't be made.
     *
     * The source is the loose file in the share folder. A share from before
     * zips were written on download may still be packed in one, and then
     * the file is pulled out of that zip into a temp file.
     *
     * A failure leaves a marker file behind so the same file isn't unzipped
     * and converted again on every request; it's tried again after an hour.
     * Share::cleanFiles removes the folder.
     *
     * A source encrypted at rest (a file, or an old zip kept encrypted by
     * erugo-security) is decrypted into a temp folder outside the
     * storage folder that only this user can read, removed straight after.
     * Its thumbnail is encrypted too; fileResponseWithCaching decrypts it.
     */
    public function shareFileThumbnail(Share $share, File $file, string $size = 'small'): ?string
    {
        if (!$this->canGenerateThumbnail($file->type, $file->name)) {
            return null;
        }

        if (!isset(self::THUMB_SIZES[$size])) {
            $size = 'small';
        }

        $cacheDir = storage_path('app/shares/thumbs/' . $share->id);
        $thumbPath = $cacheDir . '/' . $this->thumbCacheFilename($file->id, $size);
        $failedMarker = $cacheDir . '/' . $file->id . '.failed';

        if (is_file($thumbPath)) {
            return $this->readableThumbnail($thumbPath);
        }

        if (is_file($failedMarker) && filemtime($failedMarker) > time() - self::FAILED_RETRY_SECONDS) {
            return null;
        }

        if (!is_dir($cacheDir)) {
            mkdir($cacheDir, 0755, true);
        }

        // One request makes it; others asking for the same one wait here and
        // then find it in the cache. A file lock, so that a page full of
        // thumbnails doesn't mean a page full of database writes.
        $lock = fopen($thumbPath . '.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            return null;
        }

        try {
            clearstatcache();
            if (is_file($thumbPath)) {
                return $this->readableThumbnail($thumbPath);
            }

            $sharePath = storage_path('app/shares/' . $share->path);
            $source = PathGuard::singleShareFile($sharePath, $file->full_path, $file->name);
            $tempFile = null;
            $workDir = null;

            try {
                if ($source && StorageEncryption::isEncrypted($source)) {
                    $workDir = $this->makeWorkDir();
                    $source = $workDir ? $this->decryptInto($source, $file->name, ['file_id' => $file->id], $workDir) : null;
                    if (!$source) {
                        $this->markFailedUnlessKeyMissing($failedMarker);
                        return null;
                    }
                }

                $zipPath = $sharePath . '.zip';
                if (!$source && StorageEncryption::isEncrypted($zipPath)) {
                    $workDir = $this->makeWorkDir();
                    $source = $workDir ? $this->extractFromEncryptedZip($zipPath, $file, $workDir) : null;
                    if (!$source) {
                        $this->markFailedUnlessKeyMissing($failedMarker);
                        return null;
                    }
                }

                if (!$source) {
                    $source = $tempFile = $this->extractFromShareZip($zipPath, $file);
                }

                if (!$source) {
                    // Not on disk and not in an old zip. Don't mark it as failed:
                    // the share may be in the middle of being unpacked.
                    return null;
                }

                // With encryption on, the thumbnail of a file that is still
                // plain (EncryptShareFiles hasn't got to it yet) is encrypted
                // too, so it isn't left plain once the file is encrypted.
                if (!$workDir && app(StorageEncryption::class)->isEnabled()) {
                    $workDir = $this->makeWorkDir();
                    if (!$workDir) {
                        return null;
                    }
                }

                // The thumbnail of an encrypted file is made in the work folder
                // and only moved into the cache once it is encrypted.
                $output = $workDir ? $workDir . '/thumb.webp' : $thumbPath;

                try {
                    $made = $this->generateThumbnailFromPath($source, $output, $file->type, $file->name, $this->resolveWidth($size));
                    if ($made && $workDir) {
                        $made = $this->storeEncryptedThumbnail($output, $thumbPath);
                    }
                } catch (\Throwable $e) {
                    Log::warning('Share thumbnail failed', ['file_id' => $file->id, 'error' => $e->getMessage()]);
                    $made = false;
                } finally {
                    if ($tempFile && is_file($tempFile)) {
                        unlink($tempFile);
                    }
                }
            } finally {
                if ($workDir) {
                    $this->removeWorkDir($workDir);
                }
            }

            if (!$made) {
                @touch($failedMarker);
                return null;
            }

            return $thumbPath;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
            @unlink($thumbPath . '.lock');
        }
    }

    /**
     * Make the thumbnail of a stored file that isn't in a share (a liveshare
     * file) at $thumbPath. True if it was made, or is there.
     *
     * As for shareFileThumbnail: one request makes it while others wait, and
     * one that failed is not tried again for FAILED_RETRY_SECONDS (marker
     * $thumbPath.failed). A source encrypted at rest is decrypted into a
     * work folder first, and the thumbnail is encrypted when its source is
     * or encryption is on. With encryption on, a plain source is copied into
     * the work folder through StorageEncryption::openStream, so a file that
     * gets encrypted meanwhile is still read right.
     */
    public function storedFileThumbnail(string $sourcePath, string $thumbPath, string $mimeType, string $filename, int $width = 200): bool
    {
        if (!$this->canGenerateThumbnail($mimeType, $filename)) {
            return false;
        }

        $failedMarker = $thumbPath . '.failed';
        if (is_file($failedMarker) && filemtime($failedMarker) > time() - self::FAILED_RETRY_SECONDS) {
            return false;
        }

        $lock = fopen($thumbPath . '.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            return false;
        }

        try {
            clearstatcache();
            if (is_file($thumbPath) && $this->readableThumbnail($thumbPath)) {
                return true;
            }

            try {
                $made = $this->makeStoredFileThumbnail($sourcePath, $thumbPath, $mimeType, $filename, $width);
            } catch (\Throwable $e) {
                Log::warning('Stored file thumbnail failed', ['path' => $sourcePath, 'error' => $e->getMessage()]);
                $made = false;
            }
            if (!$made) {
                if (StorageEncryption::isEncrypted($sourcePath)) {
                    $this->markFailedUnlessKeyMissing($failedMarker);
                } else {
                    @touch($failedMarker);
                }
            }

            return $made;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
            @unlink($thumbPath . '.lock');
        }
    }

    private function makeStoredFileThumbnail(string $sourcePath, string $thumbPath, string $mimeType, string $filename, int $width): bool
    {
        $encryption = app(StorageEncryption::class);
        if (!StorageEncryption::isEncrypted($sourcePath) && !$encryption->isEnabled()) {
            return $this->generateThumbnailFromPath($sourcePath, $thumbPath, $mimeType, $filename, $width);
        }

        $workDir = $this->makeWorkDir();
        if (!$workDir) {
            return false;
        }

        try {
            $source = $this->decryptInto($sourcePath, $filename, ['path' => $sourcePath], $workDir);
            if (!$source) {
                return false;
            }

            $output = $workDir . '/thumb.webp';

            return $this->generateThumbnailFromPath($source, $output, $mimeType, $filename, $width)
                && $this->storeEncryptedThumbnail($output, $thumbPath);
        } finally {
            $this->removeWorkDir($workDir);
        }
    }

    /**
     * Mark a thumbnail whose encrypted source couldn't be decrypted (not
     * readable with the key, or too large) as failed, so it isn't tried
     * again before FAILED_RETRY_SECONDS. Not when there is no key: that is
     * not the file's fault, and it is made once the key is set.
     */
    private function markFailedUnlessKeyMissing(string $failedMarker): void
    {
        if (app(StorageEncryption::class)->hasKey()) {
            @touch($failedMarker);
        }
    }

    /**
     * A cached thumbnail's path, or null if it is encrypted and there is no
     * key to read it with.
     */
    public function readableThumbnail(string $thumbPath): ?string
    {
        if (StorageEncryption::isEncrypted($thumbPath) && !app(StorageEncryption::class)->hasKey()) {
            return null;
        }

        return $thumbPath;
    }

    /**
     * A new temp folder outside the storage folder that only this user can
     * read. Content that is encrypted at rest is decrypted in there, and the
     * converters leave their own temp files beside their output, so they
     * land in there too. Null if it can't be made.
     */
    private function makeWorkDir(): ?string
    {
        return WorkFolders::make(WorkFolders::THUMBNAIL);
    }

    private function removeWorkDir(string $dir): void
    {
        WorkFolders::remove($dir);
    }

    /**
     * Write $chunks to a file in the work folder named like $file (some of
     * the converters go by the extension), and return its path, or null if
     * it couldn't be written.
     *
     * @param iterable<string> $chunks
     */
    private function writeIntoWorkDir(string $workDir, string $filename, array $context, iterable $chunks): ?string
    {
        $extension = preg_replace('/[^A-Za-z0-9]/', '', pathinfo($filename, PATHINFO_EXTENSION));
        $path = $workDir . '/source' . ($extension !== '' ? '.' . $extension : '');

        $out = @fopen($path, 'xb');
        if (!$out) {
            return null;
        }
        chmod($path, 0600);

        try {
            foreach ($chunks as $bytes) {
                if (fwrite($out, $bytes) !== strlen($bytes)) {
                    throw new \RuntimeException('Write failed');
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Could not decrypt a stored file for its thumbnail', $context + ['error' => $e->getMessage()]);
            return null;
        } finally {
            fclose($out);
        }

        return $path;
    }

    /**
     * Copy the content of a stored file into the work folder, decrypted if
     * it is encrypted at rest. Plain or encrypted is decided when the file
     * is opened. Null if it can't be, or is larger than
     * WorkFolders::maxPlainSize().
     */
    private function decryptInto(string $path, string $filename, array $context, string $workDir): ?string
    {
        $encryption = app(StorageEncryption::class);
        if (StorageEncryption::isEncrypted($path) && !$encryption->hasKey()) {
            Log::warning('Stored file is encrypted but STORAGE_ENCRYPTION_KEY is not set', $context);
            return null;
        }

        try {
            $in = $encryption->openStream($path);
        } catch (\Throwable $e) {
            Log::warning('Could not decrypt a stored file for its thumbnail', $context + ['error' => $e->getMessage()]);
            return null;
        }

        $size = fstat($in)['size'] ?? PHP_INT_MAX;
        if ($size > WorkFolders::maxPlainSize()) {
            fclose($in);
            Log::info('No thumbnail: file too large to decrypt into a temp folder', $context + ['size' => $size]);
            return null;
        }

        try {
            return $this->writeIntoWorkDir($workDir, $filename, $context, (static function () use ($in) {
                while (!feof($in)) {
                    $bytes = fread($in, StorageEncryption::CHUNK_SIZE);
                    if ($bytes === false) {
                        throw new \RuntimeException('Read failed');
                    }
                    if ($bytes === '') {
                        break;
                    }
                    yield $bytes;
                }
            })());
        } finally {
            fclose($in);
        }
    }

    /**
     * Copy one file out of a share's zip that is encrypted at rest into the
     * work folder, or null if the zip or the file can't be read.
     */
    private function extractFromEncryptedZip(string $zipPath, File $file, string $workDir): ?string
    {
        $encryption = app(StorageEncryption::class);
        if (!$encryption->hasKey()) {
            Log::warning('Share zip is encrypted but STORAGE_ENCRYPTION_KEY is not set', ['file_id' => $file->id]);
            return null;
        }

        try {
            $zip = new ZipEntryReader($encryption->open($zipPath));
            $entry = $zip->find($file->full_path ? trim($file->full_path, '/') . '/' . $file->name : $file->name) ?? $zip->find($file->name);
        } catch (\Throwable $e) {
            Log::warning('Could not read encrypted share zip for a thumbnail', ['file_id' => $file->id, 'error' => $e->getMessage()]);
            return null;
        }

        if ($entry && $entry['size'] > WorkFolders::maxPlainSize()) {
            Log::info('No thumbnail: file too large to decrypt into a temp folder', ['file_id' => $file->id, 'size' => $entry['size']]);
            return null;
        }

        return $entry ? $this->writeIntoWorkDir($workDir, $file->name, ['file_id' => $file->id], $zip->stream($entry)) : null;
    }

    /** Encrypt a thumbnail made in a temp file and move it into the cache. */
    private function storeEncryptedThumbnail(string $plain, string $thumbPath): bool
    {
        // Encrypted next to the cached name, then renamed, so a request
        // never sees half of it.
        $part = $thumbPath . '.part-' . bin2hex(random_bytes(4));
        $in = fopen($plain, 'rb');
        if (!$in) {
            return false;
        }
        try {
            $size = fstat($in)['size'];
            app(StorageEncryption::class)->writeEncrypted($part, $size, (static function () use ($in, $size) {
                for ($done = 0; $done < $size; $done += StorageEncryption::CHUNK_SIZE) {
                    yield StorageEncryption::readExactly($in, min(StorageEncryption::CHUNK_SIZE, $size - $done));
                }
            })());
        } finally {
            fclose($in);
        }

        if (!rename($part, $thumbPath)) {
            @unlink($part);
            return false;
        }

        return true;
    }

    /**
     * Copy one file out of a share's zip into a temp file and return its
     * path, or null if the zip or the file isn't there.
     */
    private function extractFromShareZip(string $zipPath, File $file): ?string
    {
        if (!is_file($zipPath)) {
            return null;
        }

        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return null;
        }

        try {
            $index = $zip->locateName($file->full_path ? $file->full_path . '/' . $file->name : $file->name);
            if ($index === false) {
                $index = $zip->locateName($file->name);
            }
            if ($index === false) {
                return null;
            }

            $stream = $zip->getStream($zip->getNameIndex($index));
            if (!$stream) {
                return null;
            }

            // Keep the extension: some of the converters go by it.
            $tempFile = sys_get_temp_dir() . '/erugo_thumb_' . $file->id . '_' . uniqid();
            $extension = preg_replace('/[^A-Za-z0-9]/', '', pathinfo($file->name, PATHINFO_EXTENSION));
            if ($extension !== '') {
                $tempFile .= '.' . $extension;
            }

            $out = fopen($tempFile, 'wb');
            stream_copy_to_stream($stream, $out);
            fclose($out);
            fclose($stream);

            return $tempFile;
        } finally {
            $zip->close();
        }
    }

    /**
     * Return a file response with caching headers.
     */
    public function fileResponseWithCaching(string $path, string $contentType)
    {
        $lastModified = filemtime($path);
        $etag = md5_file($path);
        $headers = [
            'Content-Type' => $contentType,
            'Cache-Control' => 'public, max-age=86400',
            'ETag' => '"' . $etag . '"',
            'Last-Modified' => gmdate('D, d M Y H:i:s', $lastModified) . ' GMT',
        ];

        // A thumbnail of a file encrypted at rest is encrypted too. It is
        // small, so it's decrypted in memory.
        if (StorageEncryption::isEncrypted($path)) {
            $reader = app(StorageEncryption::class)->open($path);
            try {
                return response($reader->read(0, $reader->size()), 200, $headers);
            } finally {
                $reader->close();
            }
        }

        return response()->file($path, $headers);
    }

    /**
     * Generate an image thumbnail.
     */
    public function generateImageThumbnail(string $sourcePath, string $outputPath, int $width = 200): void
    {
        $manager = new ImageManager(new Driver());
        $image = $manager->read($sourcePath);
        $image->scale(width: $width);
        $encoded = $image->toWebp(80);
        file_put_contents($outputPath, $encoded);
    }

    /**
     * Generate a thumbnail from a HEIC/HEIF file using heif-convert.
     */
    public function generateHeicThumbnail(string $heicPath, string $outputPath, int $width = 200): void
    {
        $tempPath = $outputPath . '.tmp.png';

        // Try ffmpeg first
        $command = sprintf(
            'ffmpeg -i %s -vframes 1 -y %s 2>&1',
            escapeshellarg($heicPath),
            escapeshellarg($tempPath)
        );

        exec($command, $output, $returnCode);

        // If ffmpeg fails, try fallback methods
        if ($returnCode !== 0 || !file_exists($tempPath)) {
            $tempPath = $outputPath . '.tmp.jpg';
            $extracted = false;

            // Try exiftool embedded preview tags
            foreach (['PreviewImage', 'JpgFromRaw', 'ThumbnailImage'] as $tag) {
                $command = sprintf(
                    'exiftool -b -%s %s 2>/dev/null',
                    $tag,
                    escapeshellarg($heicPath)
                );
                $previewData = shell_exec($command);

                if ($previewData && strlen($previewData) > 100) {
                    file_put_contents($tempPath, $previewData);
                    $extracted = true;
                    break;
                }
            }

            // Try ImageMagick as last resort
            if (!$extracted) {
                $tempPath = $outputPath . '.tmp.png';
                $command = sprintf(
                    'convert %s[0] -thumbnail %dx%d %s 2>&1',
                    escapeshellarg($heicPath),
                    $width,
                    $width,
                    escapeshellarg($tempPath)
                );
                exec($command, $convertOutput, $convertReturnCode);

                if ($convertReturnCode !== 0 || !file_exists($tempPath)) {
                    Log::warning('HEIC thumbnail generation failed (all methods)', [
                        'source' => $heicPath,
                        'convert_output' => implode("\n", $convertOutput ?? []),
                    ]);
                    return;
                }
            }
        }

        // Convert to webp and resize
        try {
            $manager = new ImageManager(new Driver());
            $image = $manager->read($tempPath);
            $image->scale(width: $width);
            $encoded = $image->toWebp(80);
            file_put_contents($outputPath, $encoded);
        } catch (\Exception $e) {
            Log::warning('HEIC thumbnail conversion to webp failed', [
                'source' => $heicPath,
                'error' => $e->getMessage(),
            ]);
        } finally {
            if (file_exists($tempPath)) {
                unlink($tempPath);
            }
        }
    }

    /**
     * Generate a video thumbnail using ffmpeg.
     */
    public function generateVideoThumbnail(string $videoPath, string $outputPath, int $width = 200): void
    {
        $tempPath = $outputPath . '.tmp.png';

        // Try to extract a frame at 1 second
        $command = sprintf(
            'ffmpeg -ss 00:00:01 -i %s -vframes 1 -vf "scale=%d:-1" -y %s 2>/dev/null',
            escapeshellarg($videoPath),
            $width,
            escapeshellarg($tempPath)
        );

        exec($command, $output, $returnCode);

        // If that fails, try first frame
        if ($returnCode !== 0 || !file_exists($tempPath)) {
            $command = sprintf(
                'ffmpeg -i %s -vframes 1 -vf "scale=%d:-1" -y %s 2>/dev/null',
                escapeshellarg($videoPath),
                $width,
                escapeshellarg($tempPath)
            );
            exec($command, $output, $returnCode);
        }

        // Convert to webp
        if (file_exists($tempPath)) {
            $manager = new ImageManager(new Driver());
            $image = $manager->read($tempPath);
            $encoded = $image->toWebp(80);
            file_put_contents($outputPath, $encoded);
            unlink($tempPath);
        }
    }

    /**
     * Generate a thumbnail from audio file's embedded cover art using ffmpeg.
     */
    public function generateAudioThumbnail(string $audioPath, string $outputPath, int $width = 200): void
    {
        $tempPath = $outputPath . '.tmp.png';

        // Extract embedded cover art from audio file
        $command = sprintf(
            'ffmpeg -i %s -an -vcodec copy -y %s 2>/dev/null',
            escapeshellarg($audioPath),
            escapeshellarg($tempPath)
        );

        exec($command, $output, $returnCode);

        // If direct copy fails, try extracting as image
        if ($returnCode !== 0 || !file_exists($tempPath)) {
            $command = sprintf(
                'ffmpeg -i %s -an -vf "scale=%d:-1" -y %s 2>/dev/null',
                escapeshellarg($audioPath),
                $width,
                escapeshellarg($tempPath)
            );
            exec($command, $output, $returnCode);
        }

        // Convert to webp and resize
        if (file_exists($tempPath)) {
            try {
                $manager = new ImageManager(new Driver());
                $image = $manager->read($tempPath);
                $image->scale(width: $width);
                $encoded = $image->toWebp(80);
                file_put_contents($outputPath, $encoded);
            } catch (\Exception $e) {
                // Cover art extraction failed
            } finally {
                unlink($tempPath);
            }
        }
    }

    /**
     * Generate a thumbnail from EPUB cover image.
     */
    public function generateEpubThumbnail(string $epubPath, string $outputPath, int $width = 200): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($epubPath) !== true) {
            return;
        }

        $coverImage = null;

        // Common cover image locations/patterns in EPUBs
        $coverPatterns = [
            'cover.jpg', 'cover.jpeg', 'cover.png', 'cover.gif',
            'Cover.jpg', 'Cover.jpeg', 'Cover.png', 'Cover.gif',
            'OEBPS/cover.jpg', 'OEBPS/cover.jpeg', 'OEBPS/cover.png',
            'OEBPS/images/cover.jpg', 'OEBPS/images/cover.jpeg', 'OEBPS/images/cover.png',
            'OEBPS/Images/cover.jpg', 'OEBPS/Images/cover.jpeg', 'OEBPS/Images/cover.png',
            'images/cover.jpg', 'images/cover.jpeg', 'images/cover.png',
            'Images/cover.jpg', 'Images/cover.jpeg', 'Images/cover.png',
        ];

        // Try common cover locations first
        foreach ($coverPatterns as $pattern) {
            if ($zip->locateName($pattern) !== false) {
                $coverImage = $pattern;
                break;
            }
        }

        // If not found, search for any file with 'cover' in the name
        if (!$coverImage) {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $filename = $zip->getNameIndex($i);
                $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
                if (in_array($ext, ['jpg', 'jpeg', 'png', 'gif'])) {
                    if (stripos(basename($filename), 'cover') !== false) {
                        $coverImage = $filename;
                        break;
                    }
                }
            }
        }

        // If still not found, try parsing the OPF file to find the cover
        if (!$coverImage) {
            $coverImage = $this->findEpubCoverFromOpf($zip);
        }

        if (!$coverImage) {
            $zip->close();
            return;
        }

        // Extract cover to temp file
        $tempPath = $outputPath . '.tmp.' . pathinfo($coverImage, PATHINFO_EXTENSION);
        $coverData = $zip->getFromName($coverImage);
        $zip->close();

        if (!$coverData) {
            return;
        }

        file_put_contents($tempPath, $coverData);

        // Convert to webp thumbnail
        try {
            $manager = new ImageManager(new Driver());
            $image = $manager->read($tempPath);
            $image->scale(width: $width);
            $encoded = $image->toWebp(80);
            file_put_contents($outputPath, $encoded);
        } catch (\Exception $e) {
            // Cover extraction failed
        } finally {
            if (file_exists($tempPath)) {
                unlink($tempPath);
            }
        }
    }

    /**
     * Find cover image path from EPUB's OPF metadata file.
     */
    public function findEpubCoverFromOpf(\ZipArchive $zip): ?string
    {
        // Find the OPF file (usually content.opf or package.opf)
        $opfPath = null;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $filename = $zip->getNameIndex($i);
            if (preg_match('/\.opf$/i', $filename)) {
                $opfPath = $filename;
                break;
            }
        }

        if (!$opfPath) {
            return null;
        }

        $opfContent = $zip->getFromName($opfPath);
        if (!$opfContent) {
            return null;
        }

        $opfDir = dirname($opfPath);
        if ($opfDir === '.') {
            $opfDir = '';
        } else {
            $opfDir .= '/';
        }

        // Try to find cover meta element: <meta name="cover" content="cover-image-id"/>
        if (preg_match('/<meta[^>]*name=["\']cover["\'][^>]*content=["\']([^"\']+)["\']/', $opfContent, $matches) ||
            preg_match('/<meta[^>]*content=["\']([^"\']+)["\'][^>]*name=["\']cover["\']/', $opfContent, $matches)) {
            $coverId = $matches[1];

            // Find the item with this id
            if (preg_match('/<item[^>]*id=["\']' . preg_quote($coverId, '/') . '["\'][^>]*href=["\']([^"\']+)["\']/', $opfContent, $hrefMatches) ||
                preg_match('/<item[^>]*href=["\']([^"\']+)["\'][^>]*id=["\']' . preg_quote($coverId, '/') . '["\']/', $opfContent, $hrefMatches)) {
                return $opfDir . $hrefMatches[1];
            }
        }

        // Try to find item with properties="cover-image"
        if (preg_match('/<item[^>]*properties=["\'][^"\']*cover-image[^"\']*["\'][^>]*href=["\']([^"\']+)["\']/', $opfContent, $matches) ||
            preg_match('/<item[^>]*href=["\']([^"\']+)["\'][^>]*properties=["\'][^"\']*cover-image[^"\']*["\']/', $opfContent, $matches)) {
            return $opfDir . $matches[1];
        }

        return null;
    }

    /**
     * Generate a thumbnail from PDF first page.
     */
    public function generatePdfThumbnail(string $pdfPath, string $outputPath, int $width = 200): void
    {
        $tempPath = $outputPath . '.tmp.png';

        // Scale DPI proportionally so the rasterised page has enough pixels
        // for the requested width (72 DPI is the baseline for 200px thumbnails).
        $dpi = (int) max(72, round($width / 200 * 72));

        // Try pdftoppm first (from poppler-utils)
        // Use -singlefile to avoid -1 suffix, -r for resolution (lower = smaller/faster)
        $command = sprintf(
            'pdftoppm -png -singlefile -f 1 -l 1 -r %d %s %s 2>&1',
            $dpi,
            escapeshellarg($pdfPath),
            escapeshellarg($outputPath . '.tmp')
        );
        exec($command, $output, $returnCode);

        // -singlefile outputs without page number suffix
        $pdftoppmOutput = $outputPath . '.tmp.png';
        if ($returnCode === 0 && file_exists($pdftoppmOutput)) {
            $tempPath = $pdftoppmOutput;
        } else {
            // Try without -singlefile (older versions)
            $command = sprintf(
                'pdftoppm -png -f 1 -l 1 -r %d %s %s 2>&1',
                $dpi,
                escapeshellarg($pdfPath),
                escapeshellarg($outputPath . '.tmp')
            );
            exec($command, $output, $returnCode);

            // This version adds -1 suffix
            $pdftoppmOutput = $outputPath . '.tmp-1.png';
            if ($returnCode === 0 && file_exists($pdftoppmOutput)) {
                $tempPath = $pdftoppmOutput;
            }
        }

        // Convert to webp and resize
        if (file_exists($tempPath)) {
            try {
                $manager = new ImageManager(new Driver());
                $image = $manager->read($tempPath);
                $image->scale(width: $width);
                $encoded = $image->toWebp(80);
                file_put_contents($outputPath, $encoded);
            } catch (\Exception $e) {
                // PDF thumbnail generation failed
            } finally {
                if (file_exists($tempPath)) {
                    unlink($tempPath);
                }
            }
        }
    }

    /**
     * Generate a thumbnail from PSD file using ImageMagick.
     */
    public function generatePsdThumbnail(string $psdPath, string $outputPath, int $width = 200): void
    {
        $tempPath = $outputPath . '.tmp.png';

        // Use ImageMagick to convert PSD to temporary PNG
        // [0] selects the composite/flattened image layer
        $convertCommand = sprintf(
            'convert %s[0] -thumbnail %dx%d %s 2>/dev/null',
            escapeshellarg($psdPath),
            $width,
            $width,
            escapeshellarg($tempPath)
        );
        shell_exec($convertCommand);

        // Convert to webp
        if (file_exists($tempPath) && filesize($tempPath) > 0) {
            try {
                $manager = new ImageManager(new Driver());
                $image = $manager->read($tempPath);
                $encoded = $image->toWebp(80);
                file_put_contents($outputPath, $encoded);
            } catch (\Exception $e) {
                // PSD thumbnail conversion failed
            } finally {
                if (file_exists($tempPath)) {
                    unlink($tempPath);
                }
            }
        }
    }

    /**
     * Generate a thumbnail from a DNG file.
     */
    public function generateDngThumbnail(string $dngPath, string $outputPath, int $width = 200): void
    {
        $tempPath = $outputPath . '.tmp.png';
        $previewPath = $outputPath . '.tmp.jpg';

        // The DNG's orientation applies to the previews inside it, which don't
        // always carry their own. -auto-orient turns the image upright. In
        // ImageMagick 7 -orient is a setting that is written back out, so it is
        // reset to TopLeft afterwards, and -strip drops the EXIF copy. Otherwise
        // the Imagick driver below would rotate the PNG a second time.
        $names = [1 => 'TopLeft', 'TopRight', 'BottomRight', 'BottomLeft', 'LeftTop', 'RightTop', 'RightBottom', 'LeftBottom'];
        $orientation = (int) trim((string) shell_exec(sprintf('exiftool -n -Orientation -s3 %s 2>/dev/null', escapeshellarg($dngPath))));
        $upright = (isset($names[$orientation]) ? '-orient ' . $names[$orientation] . ' ' : '')
            . '-auto-orient -orient TopLeft -strip';

        try {
            // Most DNGs, iPhone ProRAW included, hold a full-size JPEG preview.
            // ImageMagick's TIFF reader decodes the iPhone one mirrored, so the
            // JPEG is taken out with exiftool instead. jpeg:size lets the JPEG
            // decoder skip most of the pixels.
            foreach (['PreviewImage', 'JpgFromRaw'] as $tag) {
                shell_exec(sprintf('exiftool -b -%s %s > %s 2>/dev/null', $tag, escapeshellarg($dngPath), escapeshellarg($previewPath)));
                if (is_file($previewPath) && filesize($previewPath) > 100) {
                    shell_exec(sprintf(
                        'convert -define jpeg:size=%dx%d %s %s -thumbnail %dx%d %s 2>/dev/null',
                        $width * 2,
                        $width * 2,
                        escapeshellarg($previewPath),
                        $upright,
                        $width,
                        $width,
                        escapeshellarg($tempPath)
                    ));
                    break;
                }
            }

            // No preview: read the DNG's first image, usually a small RGB
            // thumbnail, as a TIFF. The tiff: prefix matters because ImageMagick
            // 7.1.2 would otherwise send some DNGs to its RAW coder, which needs
            // libraw and isn't installed.
            if (!is_file($tempPath) || filesize($tempPath) === 0) {
                shell_exec(sprintf(
                    'convert tiff:%s[0] %s -thumbnail %dx%d %s 2>/dev/null',
                    escapeshellarg($dngPath),
                    $upright,
                    $width,
                    $width,
                    escapeshellarg($tempPath)
                ));
            }

            if (is_file($tempPath) && filesize($tempPath) > 0) {
                $manager = new ImageManager(new Driver());
                file_put_contents($outputPath, $manager->read($tempPath)->toWebp(80));
            }
        } catch (\Exception $e) {
            // DNG thumbnail conversion failed
        } finally {
            foreach ([$tempPath, $previewPath] as $path) {
                if (file_exists($path)) {
                    unlink($path);
                }
            }
        }
    }
}
