<?php

namespace App\Services;

/** Filesystem half of the publication protocol. No replacement, copying or
 * recursive deletion of published data. The caller owns the upload locks. */
final class PublicationFilesystem
{
    public function __construct(private ?string $base = null) {}

    private function root(): string
    {
        $base = realpath($this->base ?? storage_path('app'));
        if ($base === false || !is_dir($base)) throw new \RuntimeException('Publication storage is missing');
        return $base;
    }

    public function path(string $relative): string
    {
        if (str_contains($relative, "\0") || str_contains($relative, '\\')) throw new \RuntimeException('Invalid publication path');
        $parts = explode('/', $relative);
        if (!in_array($parts[0], ['uploads', 'shares'], true)) throw new \RuntimeException('Invalid publication root');
        $path = $this->root();
        foreach ($parts as $part) {
            if ($part === '' || $part === '.' || $part === '..') throw new \RuntimeException('Invalid publication path component');
            $path .= '/' . $part;
            clearstatcache(true, $path);
            if (is_link($path)) throw new \RuntimeException('Symlink in publication path');
        }
        return $path;
    }

    public function exists(string $relative): bool
    {
        return file_exists($this->path($relative));
    }

    public function identity(string $relative): array
    {
        $path = $this->path($relative);
        $stat = @stat($path);
        if (!$stat || !is_file($path)) throw new \RuntimeException('Publication file missing');
        return ['dev' => (int) $stat['dev'], 'ino' => (int) $stat['ino'], 'size' => (int) $stat['size']];
    }

    private function sync(string $path): void
    {
        // PHP on Linux supports fsync on directories opened for reading.
        $handle = @fopen($path, 'rb');
        if (!$handle) throw new \RuntimeException('Cannot open publication path for synchronization');
        try {
            if (!fsync($handle)) throw new \RuntimeException('Cannot synchronize publication path');
        } finally { fclose($handle); }
    }

    private function ensureDirectory(string $relative): void
    {
        $path = $this->path($relative);
        if (is_dir($path)) return;
        if (file_exists($path)) throw new \RuntimeException('Publication directory conflicts with a file');
        $parent = dirname($relative);
        if ($parent !== '.') $this->ensureDirectory($parent);
        if (!@mkdir($path, 0750) && !is_dir($path)) throw new \RuntimeException('Cannot create publication directory');
        $this->sync(dirname($path));
        $this->sync($path);
    }

    public function prepareDirectory(string $relative): void
    {
        $this->ensureDirectory(dirname($relative));
        $path = $this->path($relative);
        // Exclusive mkdir: do not adopt a concurrent integration's directory.
        if (!@mkdir($path,0750)) throw new \RuntimeException('Share directory already exists or could not be created');
        $this->sync(dirname($path));
        $this->sync($path);
    }

    /** Refuse cross-device moves: PHP rename can silently copy/unlink across
     * filesystems, which would violate our recovery protocol. */
    public function move(string $from, string $to, array $identity): void
    {
        $source = $this->path($from);
        $target = $this->path($to);
        if ($this->identity($from) !== $identity || $this->exists($to)) throw new \RuntimeException('Publication move conflict');
        $this->ensureDirectory(dirname($to));
        $destinationDevice = @stat(dirname($target));
        if (!$destinationDevice || (int) $destinationDevice['dev'] !== $identity['dev']) throw new \RuntimeException('Publication requires uploads and shares on the same filesystem');
        $this->sync($source);
        // Only the upload owner and this operation can mutate the source/target.
        if (!@rename($source, $target)) throw new \RuntimeException('Cannot atomically move publication file');
        $this->sync(dirname($source));
        if (dirname($source) !== dirname($target)) $this->sync(dirname($target));
        if ($this->identity($to) !== $identity) throw new \RuntimeException('Publication move identity mismatch');
    }

    public function restore(array $entry): void
    {
        $source = $this->exists($entry['source']);
        $target = $this->exists($entry['target']);
        if ($source && !$target && $this->identity($entry['source']) === $entry['identity']) {
            $path = $this->path($entry['source']);
            $this->sync($path);
            $this->sync(dirname($path));
            return;
        }
        if (!$source && $target && $this->identity($entry['target']) === $entry['identity']) {
            $this->move($entry['target'], $entry['source'], $entry['identity']);
            return;
        }
        // Both/neither or a different inode: do not guess which bytes to destroy.
        throw new \RuntimeException('Ambiguous publication file state; manual recovery required');
    }

    public function removeEmptyTree(string $relative): void
    {
        $path = $this->path($relative);
        if (!is_dir($path)) return;
        foreach (new \FilesystemIterator($path, \FilesystemIterator::SKIP_DOTS) as $entry) {
            if ($entry->isDir() && !$entry->isLink()) $this->removeEmptyTree($relative . '/' . $entry->getFilename());
        }
        // rmdir cannot delete a file (including anything unexpected in a share).
        if (@rmdir($path)) $this->sync(dirname($path));
    }

    public function removeMetadata(string $relative): void
    {
        $path = $this->path($relative);
        if (!file_exists($path)) return;
        if (!is_file($path) || !@unlink($path)) throw new \RuntimeException('Cannot remove completed upload metadata');
        $this->sync(dirname($path));
    }
}
