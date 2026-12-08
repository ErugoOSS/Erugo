<?php

namespace App\Http\Controllers\Concerns;

use App\Models\File;
use App\Models\Share;
use App\Services\StorageEncryption;
use App\Support\FolderLock;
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
     * Move an upload into place, at a name where nothing is (a new share's
     * folder). False, logged, if it couldn't be; the upload is then left
     * where it was.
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

    /**
     * Put an upload into $folder, where a file may already be at its name.
     *
     * The upload is copied (hard-linked when it can be) into $folder under a
     * temporary name first. Then, holding the lock of $folder and of
     * $alsoLock (FolderLock), $place gets that name and renames it to where
     * it goes, which replaces what was there in one step (a clone's hard
     * link keeps the old file). It returns false if it couldn't. So nothing
     * that is there is removed before the new file is complete, and the
     * upload itself is only removed once it is in place.
     *
     * False, logged, if the upload couldn't be put in place: the upload and
     * the files of the folder are left as they were, and it can be tried
     * again.
     *
     * @param \Closure(string): bool $place
     * @param list<string> $alsoLock
     */
    protected function placeUpload(string $source, string $folder, \Closure $place, array $alsoLock = []): bool
    {
        if (!file_exists($source)) {
            Log::error('Upload to put into a share is missing', ['source' => $source]);
            return false;
        }

        $tmp = $folder . '/upload.part-' . bin2hex(random_bytes(4));
        try {
            app(StorageEncryption::class)->copyUserFile($source, $tmp);
            // A hard link keeps the upload's time: without this, a run of
            // encrypt-existing-files would take it for a stale temporary file.
            touch($tmp);
            if (FolderLock::hold(array_merge([$folder], $alsoLock), fn () => $place($tmp))) {
                @unlink($source);
                return true;
            }
            Log::error('Could not put an upload into place', ['folder' => $folder]);
        } catch (\Throwable $e) {
            Log::error('Could not put an upload into place', ['folder' => $folder, 'error' => $e->getMessage()]);
        }
        @unlink($tmp);

        return false;
    }

    /**
     * Undo a share being created whose files couldn't all be put in place:
     * its folder, its file records and itself go. Uploads not moved yet are
     * left where they are.
     */
    protected function discardNewShare(Share $share): void
    {
        $share->cleanFiles(true);
        $share->files()->delete();
        $share->delete();
    }

    /** The error for a file that couldn't be put into its share. */
    protected function unstoredUploadMessage(File $file): string
    {
        return 'The file "' . $file->name . '" could not be stored';
    }
}
