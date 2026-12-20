<?php

namespace App\Services;

use App\Models\File;
use App\Models\Share;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Changes to a share after it was created: its name and message, and the
 * names of its files. The web and app controllers both go through here, so
 * the rules are the same for both.
 *
 * A file has two names. `original_name` is what people see (the page, the
 * zip, the download). `name` is the file on disk, a cleaned-up copy made at
 * upload. A rename changes only the shown name: the file stays where it is,
 * so downloads already running and other changes to the folder never trip
 * over a moved file. Adding files replaces by shown name for the same reason
 * (UploadsController::addFilesToShare).
 */
class ShareEdits
{
    public const NAME_MAX = 255;
    public const DESCRIPTION_MAX = 500;

    /** The name is empty, too long, or has a slash or a control character. */
    public const INVALID_NAME = 'INVALID_NAME';
    /** Another file in the same folder has this name. */
    public const NAME_TAKEN = 'NAME_TAKEN';
    /** Zipped by an older version: its download would keep the old names. */
    public const SHARE_STILL_ZIPPED = 'SHARE_STILL_ZIPPED';
    /** Another change to this share's files is running. */
    public const BUSY = 'BUSY';

    /**
     * Sets the name and message given in $changes (either may be missing;
     * an empty value clears it). Validate lengths before calling.
     *
     * @param array{name?: ?string, description?: ?string} $changes
     */
    public function updateDetails(Share $share, array $changes): void
    {
        foreach (['name', 'description'] as $key) {
            if (array_key_exists($key, $changes)) {
                $value = trim((string) $changes[$key]);
                $share->{$key} = $value === '' ? null : $value;
            }
        }
        $share->save();
    }

    /**
     * Renames a file of the share. Returns null when done, or one of the
     * error constants above.
     */
    public function renameFile(Share $share, File $file, string $newName): ?string
    {
        $newName = trim($newName);
        if (!self::validName($newName)) {
            return self::INVALID_NAME;
        }

        // Two renames at once could both find a name free.
        $lock = Cache::lock('share-files:' . $share->id, 30);
        try {
            $lock->block(5);
        } catch (LockTimeoutException) {
            return self::BUSY;
        }

        try {
            if ($share->zipPath() !== null) {
                return self::SHARE_STILL_ZIPPED;
            }
            $file->refresh();
            if ($newName === $file->display_name) {
                return null;
            }
            if ($this->nameTaken($share, $file, $newName)) {
                return self::NAME_TAKEN;
            }

            $file->original_name = $newName;
            $file->save();

            return null;
        } finally {
            $lock->release();
        }
    }

    /**
     * True when another file, or a subfolder, in the same folder as $file
     * already has $name (any case). A zip with a file and a folder of the
     * same name can't be unpacked.
     */
    private function nameTaken(Share $share, File $file, string $name): bool
    {
        $folder = trim((string) $file->full_path, '/');
        $wanted = mb_strtolower($name);
        foreach ($share->files()->where('id', '!=', $file->id)->get() as $other) {
            $otherFolder = trim((string) $other->full_path, '/');
            if ($otherFolder === $folder && mb_strtolower($other->display_name) === $wanted) {
                return true;
            }
            // The first folder below $folder on the way to $other.
            $prefix = $folder === '' ? '' : $folder . '/';
            if ($otherFolder !== $folder && ($prefix === '' || str_starts_with($otherFolder . '/', $prefix))) {
                $below = explode('/', substr($otherFolder, strlen($prefix)))[0];
                if ($below !== '' && mb_strtolower($below) === $wanted) {
                    return true;
                }
            }
        }

        return false;
    }

    /** What may be shown as a file name: one level, no hidden characters. */
    public static function validName(string $name): bool
    {
        return $name !== ''
            && $name !== '.'
            && $name !== '..'
            && strlen($name) <= self::NAME_MAX
            && !str_contains($name, '/')
            && !str_contains($name, '\\')
            // Control and format characters (bidi overrides among them) make
            // a name look like something else. Invalid UTF-8 fails here too.
            && preg_match('/[\p{Cc}\p{Cf}]/u', $name) === 0;
    }
}
