<?php

namespace App\Jobs;

use App\Services\StorageEncryption;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Walk the shares directory and calculate actual disk usage by counting each
 * unique inode only once. Hard-linked files (e.g. cloned shares) share an inode
 * on disk, so this gives the true block-level consumption rather than the sum of
 * logical file sizes across all shares.
 *
 * Result is stored in the cache under 'physical_storage_bytes' and is triggered
 * by any event that changes share data on disk (upload complete, clone, delete,
 * replace file) rather than on a fixed schedule.
 */
class RecalculatePhysicalStorage implements ShouldQueue
{
    use Queueable;

    public const BY_USER = 'physical_storage_by_user';

    public function handle(): void
    {
        $sharesRoot = storage_path('app/shares');

        if (!is_dir($sharesRoot)) {
            Cache::forever('physical_storage_bytes', 0);
            Cache::forever(self::BY_USER, []);
            Cache::forever('physical_storage_calculated_at', now()->toIso8601String());
            return;
        }

        $seenInodes = [];
        $userLinks = [];
        $byUser = [];
        $totalBytes = 0;

        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($sharesRoot, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY
            );

            foreach ($iterator as $fileInfo) {
                if (!$fileInfo->isFile()) {
                    continue;
                }

                $stat = @stat($fileInfo->getPathname());
                if ($stat === false) {
                    continue;
                }

                // Key by device:inode — hard-linked files share an inode on the same device
                // and must only be counted once.
                $key = $stat['dev'] . ':' . $stat['ino'];
                if (!isset($seenInodes[$key])) {
                    $seenInodes[$key] = true;
                    $totalBytes += $stat['size'];
                }

                // Uploads live under <user id>/<share id>/. Leave shared
                // infrastructure such as thumbs/ out of individual accounts.
                $relative = substr($fileInfo->getPathname(), strlen($sharesRoot) + 1);
                $owner = explode(DIRECTORY_SEPARATOR, $relative, 2)[0];
                if (!ctype_digit($owner)) {
                    continue;
                }

                // A clone can belong to another account. Count each linked
                // file once within each owner's shares, regardless of scan order.
                $byUser[$owner] ??= ['file_bytes' => 0, 'disk_bytes' => 0];
                // file_bytes is compared with the shares' recorded sizes, which
                // are the sizes before encryption.
                try {
                    $size = StorageEncryption::plainSize($fileInfo->getPathname());
                } catch (\Throwable) {
                    $size = $stat['size'];
                }
                $byUser[$owner]['file_bytes'] += $size;
                if ($stat['nlink'] > 1) {
                    if (isset($userLinks[$owner][$key])) {
                        continue;
                    }
                    $userLinks[$owner][$key] = true;
                }
                $byUser[$owner]['disk_bytes'] += $stat['size'];
            }
        } catch (\Throwable $e) {
            Log::warning('RecalculatePhysicalStorage: scan failed — ' . $e->getMessage());
            // Don't update cache on scan failure so the last good value is preserved.
            return;
        }

        Cache::forever('physical_storage_bytes', $totalBytes);
        Cache::forever(self::BY_USER, $byUser);
        Cache::forever('physical_storage_calculated_at', now()->toIso8601String());
    }
}
