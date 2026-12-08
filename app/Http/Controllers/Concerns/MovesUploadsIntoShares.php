<?php

namespace App\Http\Controllers\Concerns;

use App\Models\File;
use App\Services\StorageEncryption;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Moving finished uploads into a share's or a live share's folder, for the
 * web and app controllers.
 *
 * A stored file that starts with the StorageEncryption magic is taken to be
 * encrypted by this server. An upload that starts with it is wrapped on its
 * way in (see StorageEncryption::moveUserFile), so it downloads exactly as
 * it was sent. Without a key it can't be, and the request is refused before
 * anything is created.
 */
trait MovesUploadsIntoShares
{
    /**
     * The first of these uploads that can't be stored, or null.
     *
     * @param Collection<int, File> $files
     */
    protected function refusedUpload(Collection $files): ?File
    {
        $encryption = app(StorageEncryption::class);
        foreach ($files as $file) {
            if ($file->temp_path && $encryption->refusesUserFile(storage_path('app/' . $file->temp_path))) {
                return $file;
            }
        }

        return null;
    }

    /** The error for refusedUpload(). */
    protected function refusedUploadMessage(File $file): string
    {
        return 'The file "' . $file->name . '" looks like a file encrypted by Erugo and can\'t be stored without STORAGE_ENCRYPTION_KEY';
    }

    /**
     * Move an upload into place. False, logged, if it couldn't be; the
     * upload is then left where it was.
     */
    protected function moveUploadIntoShare(string $source, string $dest): bool
    {
        if (!file_exists($source)) {
            return false;
        }

        try {
            app(StorageEncryption::class)->moveUserFile($source, $dest);
            return true;
        } catch (\Throwable $e) {
            Log::error('Could not move an upload into its share', ['dest' => $dest, 'error' => $e->getMessage()]);
            return false;
        }
    }
}
