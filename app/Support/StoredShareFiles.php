<?php

namespace App\Support;

use App\Models\File;
use App\Models\LiveshareFile;

/**
 * The files under storage/app/shares that encrypt-existing-files and
 * decrypt-files go through: share files, share zips from before files were
 * kept loose, and thumbnails. everywhere() adds the same under
 * storage/app/liveshares, for live shares.
 *
 * Names that are hard links to the same file (a cloned share) come out
 * together, so the file is encrypted or decrypted once and every name keeps
 * pointing at it. Symlinks are never followed.
 *
 * Temporary files that Erugo writes next to a file while it works on it
 * (.part-, .enc-, .dec-, .link- followed by 8 hex digits, and .enc-tmp,
 * .dec-tmp from erugo-security) are left out, unless a share file of that
 * name exists. A .dec- one holds decrypted content, so those that were left
 * behind by a run that stopped can be removed with staleTemporaryFiles().
 */
class StoredShareFiles
{
    private const TEMPORARY = '/\.(?:(?:part|enc|dec|link)-[0-9a-f]{8}|enc-tmp|dec-tmp)$/';

    /** Older than this, a temporary file is no longer being written. */
    private const STALE_AFTER = 3600;

    public function __construct(private ?string $root = null)
    {
        $this->root ??= storage_path('app/shares');
    }

    /**
     * Share files and live share files.
     *
     * @return list<self>
     */
    public static function everywhere(): array
    {
        return [new self(), new self(storage_path('app/liveshares'))];
    }

    /**
     * Every stored file, grouped by the file it is: each group is the list
     * of names of one file.
     *
     * @return list<list<string>>
     */
    public function groups(): array
    {
        $groups = [];
        foreach ($this->walk() as $path) {
            if ($this->isTemporary($path) || $this->isThumbnailMarker($path)) {
                continue;
            }
            $stat = @stat($path);
            if ($stat === false) {
                continue;
            }
            $groups[$stat['dev'] . ':' . $stat['ino']][] = $path;
        }

        return array_values($groups);
    }

    /**
     * Temporary files left behind more than an hour ago by a run that
     * stopped. Removing them loses nothing: the file they were made from is
     * still where it was.
     *
     * @return list<string>
     */
    public function staleTemporaryFiles(): array
    {
        $stale = [];
        foreach ($this->walk() as $path) {
            if ($this->isTemporary($path) && (int) @filemtime($path) < time() - self::STALE_AFTER) {
                $stale[] = $path;
            }
        }

        return $stale;
    }

    /** @return \Generator<string> */
    private function walk(): \Generator
    {
        if (!is_dir($this->root)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($iterator as $item) {
            if ($item->isFile() && !$item->isLink()) {
                yield $item->getPathname();
            }
        }
    }

    private function isTemporary(string $path): bool
    {
        $name = basename($path);

        return preg_match(self::TEMPORARY, $name) === 1
            && !File::where('name', $name)->whereNotNull('share_id')->exists()
            && !LiveshareFile::where('full_path', $name)->exists();
    }

    /** The lock and "failed" files of the thumbnail cache hold nothing. */
    private function isThumbnailMarker(string $path): bool
    {
        return str_starts_with($path, $this->root . '/thumbs/')
            && preg_match('/\.(?:lock|failed)$/', $path) === 1;
    }
}
