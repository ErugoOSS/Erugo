<?php

namespace App\Services;

/**
 * Read-only, seekable PHP stream over an EncryptedFileReader, so that code
 * working with fread()/fseek() reads the plaintext of a stored file.
 *
 * Open it with StorageEncryption::openStream().
 */
class EncryptedStream
{
    public const PROTOCOL = 'erugoenc';

    /** @var resource|null set by PHP when a context is given to fopen() */
    public $context;

    private EncryptedFileReader $reader;
    private int $position = 0;

    public static function register(): void
    {
        if (!in_array(self::PROTOCOL, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::PROTOCOL, self::class);
        }
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        // The reader travels in the stream context: a path alone can't open anything.
        $reader = $this->context ? (stream_context_get_options($this->context)[self::PROTOCOL]['reader'] ?? null) : null;
        if (!$reader instanceof EncryptedFileReader || $mode !== 'rb') {
            return false;
        }
        $this->reader = $reader;

        return true;
    }

    public function stream_read(int $count): string
    {
        $data = $this->reader->read($this->position, $count);
        $this->position += strlen($data);

        return $data;
    }

    public function stream_eof(): bool
    {
        return $this->position >= $this->reader->size();
    }

    public function stream_tell(): int
    {
        return $this->position;
    }

    public function stream_seek(int $offset, int $whence = SEEK_SET): bool
    {
        $target = match ($whence) {
            SEEK_SET => $offset,
            SEEK_CUR => $this->position + $offset,
            SEEK_END => $this->reader->size() + $offset,
            default => -1,
        };
        if ($target < 0) {
            return false;
        }
        $this->position = $target;

        return true;
    }

    public function stream_stat(): array
    {
        return ['size' => $this->reader->size()];
    }

    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        return false;
    }

    public function stream_close(): void
    {
        $this->reader->close();
    }
}
