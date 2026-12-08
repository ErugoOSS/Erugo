<?php

namespace App\Jobs;

use App\Models\File;
use App\Models\Share;
use App\Services\StorageEncryption;
use App\Utils\PathGuard;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Works out the CRC32 of a share's files that don't have one yet.
 *
 * A zip of the share is written as it's downloaded, and a zip needs each
 * file's CRC32. With all of them known ahead of time the zip comes out the
 * same every time, so a broken download can pick up where it stopped.
 * Without them the zip still downloads, but only from the start.
 *
 * A share with one file is never zipped, so it's left alone.
 */
class ComputeFileChecksums implements ShouldQueue
{
    use Queueable;

    public $timeout = 3600;

    public function __construct(public int $shareId)
    {
    }

    public function handle(): void
    {
        $share = Share::find($this->shareId);
        if (!$share || $share->isGone() || $share->files()->count() < 2) {
            return;
        }

        $folder = $share->folderPath();

        foreach ($share->files()->whereNull('crc32')->get() as $file) {
            $path = PathGuard::singleShareFile($folder, $file->full_path, $file->name);
            // The size and the CRC32 are those of the content, whether or
            // not the file is encrypted at rest.
            if (!$path || StorageEncryption::plainSize($path) !== (int) $file->size) {
                continue;
            }

            // A clone's files are the same files, so take the answer from
            // one that has it instead of reading the file again.
            $crc = $file->storage_id
                ? File::where('storage_id', $file->storage_id)->whereNotNull('crc32')->where('size', $file->size)->value('crc32')
                : null;

            if ($crc === null) {
                $crc = $this->crc32($path);
                if ($crc === null) {
                    continue;
                }
            }

            File::whereKey($file->id)->whereNull('crc32')->update(['crc32' => (int) $crc]);
        }
    }

    /** CRC32 of a stored file's content, or null if it can't be read. */
    private function crc32(string $path): ?int
    {
        if (!StorageEncryption::isEncrypted($path)) {
            $hash = @hash_file('crc32b', $path);

            return $hash === false ? null : hexdec($hash);
        }

        try {
            $stream = app(StorageEncryption::class)->openStream($path);
        } catch (\Throwable $e) {
            Log::warning('Cannot read encrypted share file for its checksum', ['path' => $path, 'error' => $e->getMessage()]);
            return null;
        }

        try {
            $hash = hash_init('crc32b');
            hash_update_stream($hash, $stream);

            return hexdec(hash_final($hash));
        } catch (\Throwable $e) {
            Log::warning('Cannot read encrypted share file for its checksum', ['path' => $path, 'error' => $e->getMessage()]);
            return null;
        } finally {
            fclose($stream);
        }
    }
}
