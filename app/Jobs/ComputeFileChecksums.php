<?php

namespace App\Jobs;

use App\Models\File;
use App\Models\Share;
use App\Utils\PathGuard;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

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
            if (!$path || filesize($path) !== (int) $file->size) {
                continue;
            }

            // A clone's files are the same files, so take the answer from
            // one that has it instead of reading the file again.
            $crc = $file->storage_id
                ? File::where('storage_id', $file->storage_id)->whereNotNull('crc32')->where('size', $file->size)->value('crc32')
                : null;

            if ($crc === null) {
                $hash = @hash_file('crc32b', $path);
                if ($hash === false) {
                    continue;
                }
                $crc = hexdec($hash);
            }

            File::whereKey($file->id)->whereNull('crc32')->update(['crc32' => (int) $crc]);
        }
    }
}
