<?php

namespace App\Jobs;

use App\Models\File;
use App\Models\Share;
use App\Services\StorageEncryption;
use App\Utils\PathGuard;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;

/**
 * Encrypts a share's files that are still plain, once they are in place.
 *
 * Uploads are moved into the share as they are, so a big share doesn't wait
 * on its encryption, and are encrypted here (an uploaded file that looks
 * encrypted is wrapped before it is moved in, by
 * StorageEncryption::moveUserFile). Downloads decide plain or encrypted when
 * they open a file, so they work before, during and after this.
 *
 * Only files this server wrote are in a share's folder by now, so a file
 * that already starts with the magic is ours and left alone: running this
 * twice never encrypts anything twice.
 *
 * A cloned share hard-links the same files. Encrypting renames a new file
 * into place, which would leave the other shares' names on the plain file,
 * so they are pointed at the encrypted one as well.
 *
 * The CRC32 of each file is worked out on the way, so ComputeFileChecksums
 * doesn't have to read it again.
 */
class EncryptShareFiles implements ShouldQueue
{
    use Queueable;

    public $timeout = 3600;

    public function __construct(public int $shareId)
    {
    }

    /**
     * Queue what a share needs once new files are in it: their encryption
     * when it is on, then their CRC32s.
     */
    public static function afterFilesAdded(int $shareId): void
    {
        if (app(StorageEncryption::class)->isEnabled()) {
            Bus::chain([new self($shareId), new ComputeFileChecksums($shareId)])->dispatch();
        } else {
            ComputeFileChecksums::dispatch($shareId);
        }
    }

    public function handle(StorageEncryption $encryption): void
    {
        if (!$encryption->isEnabled()) {
            return;
        }

        $share = Share::find($this->shareId);
        if (!$share || $share->isGone()) {
            return;
        }

        $folder = $share->folderPath();

        foreach ($share->files()->get() as $file) {
            $path = PathGuard::singleShareFile($folder, $file->full_path, $file->name);
            if (!$path || StorageEncryption::isEncrypted($path)) {
                continue;
            }

            try {
                $crc = $encryption->encryptFile($path, $this->otherNames($file));
            } catch (\Throwable $e) {
                Log::error('Could not encrypt a share file', ['share_id' => $share->id, 'file_id' => $file->id, 'error' => $e->getMessage()]);
                continue;
            }

            if ($crc !== null) {
                $query = $file->storage_id
                    ? File::where('storage_id', $file->storage_id)
                    : File::whereKey($file->id);
                $query->whereNull('crc32')->where('size', $file->size)->update(['crc32' => $crc]);
            }
        }

        // The disk usage counted when the files arrived was their plain size.
        RecalculatePhysicalStorage::dispatch();
    }

    /**
     * Where the clones of a file keep it. Only names that are still hard
     * links to it get changed.
     *
     * @return list<string>
     */
    private function otherNames(File $file): array
    {
        if (!$file->storage_id) {
            return [];
        }

        $names = [];
        $siblings = File::where('storage_id', $file->storage_id)
            ->where('id', '!=', $file->id)
            ->whereNotNull('share_id')
            ->with('share')
            ->get();
        foreach ($siblings as $sibling) {
            if (!$sibling->share || $sibling->share->isGone()) {
                continue;
            }
            $path = PathGuard::singleShareFile($sibling->share->folderPath(), $sibling->full_path, $sibling->name);
            if ($path) {
                $names[] = $path;
            }
        }

        return $names;
    }
}
