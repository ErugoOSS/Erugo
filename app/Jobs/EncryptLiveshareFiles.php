<?php

namespace App\Jobs;

use App\Models\Liveshare;
use App\Services\StorageEncryption;
use App\Utils\PathGuard;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Encrypts a live share's files that are still plain, once they are in
 * place. The live share counterpart of EncryptShareFiles, and the same
 * rules: uploads are moved in as they are (one that looks encrypted is
 * wrapped on the way, by StorageEncryption::moveUserFile), so a file that
 * already starts with the magic is ours and left alone. Downloads decide
 * plain or encrypted when they open a file.
 *
 * Live share files are never hard-linked, so there are no other names to
 * update.
 */
class EncryptLiveshareFiles implements ShouldQueue
{
    use Queueable;

    public $timeout = 3600;

    public function __construct(public int $liveshareId)
    {
    }

    /** Queue the encryption of a live share's new files, when it is on. */
    public static function afterFilesAdded(int $liveshareId): void
    {
        if (app(StorageEncryption::class)->isEnabled()) {
            self::dispatch($liveshareId);
        }
    }

    public function handle(StorageEncryption $encryption): void
    {
        if (!$encryption->isEnabled()) {
            return;
        }

        $liveshare = Liveshare::find($this->liveshareId);
        if (!$liveshare) {
            return;
        }

        $folder = storage_path('app/liveshares/' . $liveshare->id);

        foreach ($liveshare->files()->get() as $file) {
            $path = PathGuard::singleShareFile($folder, null, $file->full_path);
            if (!$path || StorageEncryption::isEncrypted($path)) {
                continue;
            }

            try {
                $encryption->encryptFile($path);
            } catch (\Throwable $e) {
                Log::error('Could not encrypt a live share file', ['liveshare_id' => $liveshare->id, 'file_id' => $file->id, 'error' => $e->getMessage()]);
            }
        }
    }
}
