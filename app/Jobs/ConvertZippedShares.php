<?php

namespace App\Jobs;

use App\Models\File;
use App\Models\Share;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Unpacks shares that are still stored as a zip.
 *
 * Shares used to be zipped when they were uploaded and only the zip was
 * kept. Now the files are kept loose and a zip is written as it's
 * downloaded. This goes through the old shares one at a time, puts each
 * one's files back in its folder and removes the zip (Share::unpackZip).
 *
 * It is safe to stop and run again: a share is either still its zip or fully
 * unpacked, and a zipped share keeps downloading from its zip until its turn
 * comes. A share that can't be unpacked (not enough free space, a file
 * missing from the zip) is left as it is and tried again a day later.
 *
 * Afterwards it queues a checksum run for any share whose files don't have
 * a CRC32 yet.
 */
class ConvertZippedShares implements ShouldQueue
{
    use Queueable;

    public $timeout = 3600;

    /** Stop starting new shares after this long, and carry on next run. */
    private const BUDGET_SECONDS = 2400;

    public function handle(): void
    {
        $lock = Cache::lock('convert-zipped-shares', 3600);
        if (!$lock->get()) {
            return;
        }

        try {
            $deadline = time() + self::BUDGET_SECONDS;
            $converted = 0;
            $failed = 0;

            Share::whereNotIn('status', Share::GONE_STATUSES)
                ->chunkById(200, function ($shares) use ($deadline, &$converted, &$failed) {
                    foreach ($shares as $share) {
                        if (time() > $deadline) {
                            return false;
                        }
                        if ($share->zipPath() === null || Cache::has('convert-zipped-share-failed:' . $share->id)) {
                            continue;
                        }

                        if ($share->unpackZip()) {
                            $converted++;
                        } else {
                            $failed++;
                            Cache::put('convert-zipped-share-failed:' . $share->id, true, 86400);
                        }
                    }
                });

            if ($converted > 0 || $failed > 0) {
                Log::info('Unpacked zipped shares', ['converted' => $converted, 'failed' => $failed]);
                RecalculatePhysicalStorage::dispatch();
            }

            $this->queueMissingChecksums();
        } finally {
            $lock->release();
        }
    }

    private function queueMissingChecksums(): void
    {
        $shareIds = File::whereNull('crc32')
            ->whereNotNull('share_id')
            ->whereHas('share', function ($query) {
                $query->whereNotIn('status', Share::GONE_STATUSES)->has('files', '>', 1);
            })
            ->distinct()
            ->limit(500)
            ->pluck('share_id');

        foreach ($shareIds as $shareId) {
            ComputeFileChecksums::dispatch((int) $shareId);
        }
    }
}
