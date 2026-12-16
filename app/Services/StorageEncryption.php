<?php

namespace App\Services;

use App\Support\FolderLock;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Optional encryption at rest of shared files (libsodium XChaCha20-Poly1305).
 *
 * The key is never stored by Erugo: it comes from the STORAGE_ENCRYPTION_KEY
 * environment variable (32 random bytes, base64), so a copy of the storage
 * volume or of a backup is useless without it. Losing the key means losing
 * the encrypted files.
 *
 * File format (all integers big-endian):
 *   header  "ERUGOENC" | version u8 (1) | 3 reserved bytes | chunk size u32
 *           | plaintext size u64 | nonce prefix (16) | key id (8)       = 48 bytes
 *   chunk i AEAD(plaintext[i], nonce = prefix || u64 i, aad = header || u64 i)
 *
 * The header is authenticated with every chunk, the chunk index prevents
 * reordering, and the plaintext size in the header fixes the chunk count, so
 * truncation is detected. Chunks are independent, which allows random access
 * (HTTP range requests, reading one file out of a share archive).
 *
 * A stored file is taken to be encrypted when it starts with the magic, so
 * every stored file that starts with it must have been written here.
 * Otherwise an Erugo ciphertext uploaded as a file would be stored as it is
 * and sent back decrypted. Content that comes from a user goes through
 * protectUserFile() or moveUserFile(), which encrypt such a file over again.
 */
class StorageEncryption
{
    public const SETTING_ENABLED = 'storage_encryption_enabled';
    public const ENV_KEY = 'STORAGE_ENCRYPTION_KEY';

    public const MAGIC = 'ERUGOENC';
    public const VERSION = 1;
    public const HEADER_SIZE = 48;
    public const CHUNK_SIZE = 1048576; // 1 MiB of plaintext per chunk
    public const TAG_SIZE = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES;

    private ?string $key = null;

    public function __construct(private SettingsService $settings)
    {
    }

    /** A valid key is configured in the environment. */
    public function hasKey(): bool
    {
        return $this->key() !== null;
    }

    /** The admin setting is on but no valid key is configured. */
    public function isMisconfigured(): bool
    {
        return !$this->hasKey() && $this->settings->get(self::SETTING_ENABLED) === true;
    }

    /** New shares are encrypted (admin setting, and a key is available). */
    public function isEnabled(): bool
    {
        return $this->hasKey() && $this->settings->get(self::SETTING_ENABLED) === true;
    }

    public static function isEncrypted(string $path): bool
    {
        if (!is_file($path)) {
            return false;
        }

        $handle = @fopen($path, 'rb');
        if (!$handle) {
            return false;
        }
        $magic = fread($handle, strlen(self::MAGIC));
        fclose($handle);

        return $magic === self::MAGIC;
    }

    /**
     * Size of a stored file's content, encrypted at rest or not. This is the
     * size to show, count and send; filesize() gives the size on disk.
     */
    public static function plainSize(string $path): int
    {
        clearstatcache(true, $path);
        if (!self::isEncrypted($path)) {
            $size = filesize($path);
            if ($size === false) {
                throw new RuntimeException('Cannot read file size: ' . $path);
            }

            return $size;
        }

        // Bytes 16-23 of the header. No key is needed; the value is
        // authenticated when the file is read.
        $header = file_get_contents($path, false, null, 0, self::HEADER_SIZE);
        if ($header === false || strlen($header) !== self::HEADER_SIZE) {
            throw new RuntimeException('Encrypted file is truncated or corrupted');
        }

        return unpack('J', substr($header, 16, 8))[1];
    }

    /**
     * Open a stored file for reading its content: a plain file handle, or a
     * seekable decrypting stream.
     *
     * @return resource
     */
    public function openStream(string $path)
    {
        // Whether the file is encrypted is read from the handle that is
        // returned: a plain file can be encrypted (replaced by a new file)
        // at any moment, and the open handle keeps the plain one.
        $handle = @fopen($path, 'rb');
        if (!$handle) {
            throw new RuntimeException('Cannot open file: ' . $path);
        }
        if (fread($handle, strlen(self::MAGIC)) !== self::MAGIC) {
            rewind($handle);
            return $handle;
        }

        try {
            $reader = $this->open($path, $handle);
        } catch (\Throwable $e) {
            if (is_resource($handle)) {
                fclose($handle);
            }
            throw $e;
        }

        EncryptedStream::register();
        $context = stream_context_create([EncryptedStream::PROTOCOL => ['reader' => $reader]]);
        $handle = fopen(EncryptedStream::PROTOCOL . '://file', 'rb', false, $context);
        if (!$handle) {
            throw new RuntimeException('Cannot open file: ' . $path);
        }

        return $handle;
    }

    /**
     * Encrypt a stored file in place (written to a temporary file, then
     * renamed). Already encrypted files are left alone: only for files this
     * server wrote. Content from a user goes through protectUserFile().
     *
     * $links are other names of the same file (hard links of a cloned
     * share). The rename would leave them on the plain file, so the ones
     * that are still the same file are pointed at the encrypted one too.
     *
     * Safe to run twice at once on the same file, and against a file being
     * replaced: nothing is encrypted twice, and a name that no longer points
     * at the file that was read is left alone.
     *
     * Returns the CRC32 of the content when it was encrypted here, null when
     * there was nothing to do.
     *
     * @param list<string> $links
     */
    public function encryptFile(string $path, array $links = []): ?int
    {
        return $this->encrypt($path, $links, false);
    }

    /**
     * A file whose content came from a user that can't be stored: it starts
     * with the magic and there is no key to wrap it with.
     */
    public function refusesUserFile(string $path): bool
    {
        return self::isEncrypted($path) && !$this->hasKey();
    }

    /**
     * Move a file whose content came from a user (a finished upload) to
     * $dest, in a share's folder.
     *
     * Content that starts with the magic is wrapped on the way, before it
     * is at $dest, so it is never there unwrapped; without a key it is
     * refused (throws, the source is left alone). Other content is moved as
     * it is, and encrypted afterwards by EncryptShareFiles when encryption
     * is on, with encryptFile().
     *
     * Running it again after it stopped half way gives the same result: the
     * source is only removed once $dest is in place.
     *
     * @throws RuntimeException
     */
    public function moveUserFile(string $source, string $dest): void
    {
        $part = $dest . '.part-' . bin2hex(random_bytes(4));

        if (self::isEncrypted($source)) {
            if (!$this->hasKey()) {
                throw new RuntimeException('File content looks like an encrypted Erugo file and no STORAGE_ENCRYPTION_KEY is set to wrap it: refused');
            }
            $in = fopen($source, 'rb');
            if (!$in) {
                throw new RuntimeException('Cannot open file: ' . $source);
            }
            try {
                $size = fstat($in)['size'];
                $this->writeEncrypted($part, $size, self::chunksOf($in, $size));
            } finally {
                fclose($in);
            }
            if (!rename($part, $dest)) {
                @unlink($part);
                throw new RuntimeException('Cannot move file into place: ' . $dest);
            }
            unlink($source);
            return;
        }

        // rename() is instant on the same filesystem; copy otherwise, under
        // a temporary name so half a file is never at $dest.
        if (@rename($source, $dest)) {
            return;
        }
        if (!copy($source, $part) || !rename($part, $dest)) {
            @unlink($part);
            throw new RuntimeException('Cannot move file into place: ' . $dest);
        }
        unlink($source);
    }

    /**
     * Put a copy of a file whose content came from a user at $dest, as
     * moveUserFile() does, and leave $source where it is: a hard link when
     * the filesystem allows, a copy otherwise. Content that starts with the
     * magic is wrapped on the way; $source itself is never changed, so doing
     * this again wraps it once, not twice.
     *
     * @throws RuntimeException
     */
    public function copyUserFile(string $source, string $dest): void
    {
        $part = $dest . '.part-' . bin2hex(random_bytes(4));

        try {
            if (self::isEncrypted($source)) {
                if (!$this->hasKey()) {
                    throw new RuntimeException('File content looks like an encrypted Erugo file and no STORAGE_ENCRYPTION_KEY is set to wrap it: refused');
                }
                $in = fopen($source, 'rb');
                if (!$in) {
                    throw new RuntimeException('Cannot open file: ' . $source);
                }
                try {
                    $size = fstat($in)['size'];
                    $this->writeEncrypted($part, $size, self::chunksOf($in, $size));
                } finally {
                    fclose($in);
                }
            } elseif (!@link($source, $part) && !copy($source, $part)) {
                throw new RuntimeException('Cannot copy file: ' . $source);
            }
            if (!rename($part, $dest)) {
                throw new RuntimeException('Cannot move file into place: ' . $dest);
            }
        } catch (\Throwable $e) {
            @unlink($part);
            throw $e;
        }
    }

    /**
     * Make a file whose content came from a user (an upload, a file taken
     * out of an uploaded zip) safe to store, in place.
     *
     * Content that starts with the magic is encrypted over again whether or
     * not encryption is on, so it is sent back exactly as it was given and
     * never decrypted. Without a key such a file can't be stored and this
     * throws: the caller has to refuse it. Any other content is encrypted
     * only when encryption is on.
     *
     * @throws RuntimeException
     */
    public function protectUserFile(string $path): void
    {
        if (self::isEncrypted($path)) {
            if (!$this->hasKey()) {
                throw new RuntimeException('File content looks like an encrypted Erugo file and no STORAGE_ENCRYPTION_KEY is set to wrap it: refused');
            }
            $this->encrypt($path, [], true);
            return;
        }

        if ($this->isEnabled()) {
            $this->encrypt($path, [], true);
        }
    }

    /**
     * Encrypt $path in place, and point $links that are still the same file
     * at the result. With $wrap, content that already starts with the magic
     * is encrypted over again; without it, it is left alone. Returns the
     * CRC32 of the content, or null if nothing was done.
     *
     * @param list<string> $links
     */
    private function encrypt(string $path, array $links, bool $wrap): ?int
    {
        $this->requireKey();

        $in = @fopen($path, 'rb');
        if (!$in) {
            throw new RuntimeException('Cannot open file for encryption: ' . $path);
        }

        // Another encryption of the same file waits here. Once it has the
        // lock, the checks below see that the name now points at the
        // encrypted file, and stop.
        flock($in, LOCK_EX);
        try {
            $stat = fstat($in);
            if (!self::sameFile($path, $stat)) {
                return null;
            }
            if (!$wrap && fread($in, strlen(self::MAGIC)) === self::MAGIC) {
                return null;
            }
            rewind($in);

            $links = array_values(array_filter($links, fn ($link) => $link !== $path && self::sameFile($link, $stat)));

            $size = $stat['size'];
            $hash = hash_init('crc32b');
            $tmp = $path . '.enc-' . bin2hex(random_bytes(4));
            $this->writeEncrypted($tmp, $size, (static function () use ($in, $size, $hash) {
                foreach (self::chunksOf($in, $size) as $bytes) {
                    hash_update($hash, $bytes);
                    yield $bytes;
                }
            })());

            $this->swapIn($tmp, $path, $stat, $links);

            return hexdec(hash_final($hash));
        } finally {
            flock($in, LOCK_UN);
            fclose($in);
        }
    }

    /**
     * Put $tmp at $path in place of the file described by $stat, then point
     * $links that still are that file at it too. A name that has been
     * replaced or removed since is left alone.
     *
     * The folders of $path and $links are locked (FolderLock) from the
     * check to the rename, so a file put at one of those names meanwhile by
     * an upload is not overwritten.
     *
     * @param list<string> $links
     */
    private static function swapIn(string $tmp, string $path, array $stat, array $links): void
    {
        $folders = array_map('dirname', array_merge([$path], $links));
        FolderLock::hold($folders, static fn () => self::swapInLocked($tmp, $path, $stat, $links));
    }

    /** @param list<string> $links */
    private static function swapInLocked(string $tmp, string $path, array $stat, array $links): void
    {
        if (!self::sameFile($path, $stat)) {
            @unlink($tmp);
            return;
        }
        if (!rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('Cannot replace file with its new version: ' . $path);
        }

        foreach ($links as $link) {
            $linkTmp = $link . '.link-' . bin2hex(random_bytes(4));
            // Same file, so same filesystem: link() works unless the
            // filesystem has no hard links, then it is a copy.
            if (!@link($path, $linkTmp) && !copy($path, $linkTmp)) {
                @unlink($linkTmp);
                throw new RuntimeException('Cannot update a hard link: ' . $link);
            }
            if (!self::sameFile($link, $stat) || !rename($linkTmp, $link)) {
                @unlink($linkTmp);
            }
        }
    }

    /** $path names the file $stat (from fstat) describes. */
    private static function sameFile(string $path, array $stat): bool
    {
        clearstatcache(true, $path);
        $now = @stat($path);

        return $now !== false && !is_link($path) && $now['ino'] === $stat['ino'] && $now['dev'] === $stat['dev'];
    }

    /**
     * $size bytes from $handle, in pieces of up to CHUNK_SIZE.
     *
     * @param resource $handle
     * @return \Generator<string>
     */
    private static function chunksOf($handle, int $size): \Generator
    {
        for ($done = 0; $done < $size; $done += self::CHUNK_SIZE) {
            yield self::readExactly($handle, min(self::CHUNK_SIZE, $size - $done));
        }
    }

    /**
     * Write $size bytes of plaintext, given in pieces of any size, to a new
     * encrypted file at $path. The plaintext never touches the disk. Throws,
     * and leaves nothing at $path, if the data isn't exactly $size bytes.
     *
     * @param iterable<string> $data
     */
    public function writeEncrypted(string $path, int $size, iterable $data): void
    {
        $key = $this->requireKey();
        $header = self::MAGIC
            . chr(self::VERSION) . "\0\0\0"
            . pack('N', self::CHUNK_SIZE)
            . pack('J', $size)
            . random_bytes(16)
            . $this->keyId($key);
        $prefix = substr($header, 24, 16);

        $out = @fopen($path, 'xb');
        if (!$out) {
            throw new RuntimeException('Cannot create encrypted file: ' . $path);
        }

        $index = 0;
        $written = 0;
        $writeChunk = function (string $plain) use ($out, $header, $prefix, $key, $path, &$index, &$written): void {
            $packed = pack('J', $index);
            $cipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, $header . $packed, $prefix . $packed, $key);
            if (fwrite($out, $cipher) !== strlen($cipher)) {
                throw new RuntimeException('Write failed while encrypting ' . $path);
            }
            $index++;
            $written += strlen($plain);
        };

        try {
            if (fwrite($out, $header) !== strlen($header)) {
                throw new RuntimeException('Write failed while encrypting ' . $path);
            }

            // Every chunk but the last is full; an empty file has one empty chunk.
            $buffer = '';
            foreach ($data as $bytes) {
                $buffer .= $bytes;
                if ($written + strlen($buffer) > $size) {
                    throw new RuntimeException('More data than expected while encrypting ' . $path);
                }
                while (strlen($buffer) >= self::CHUNK_SIZE) {
                    $writeChunk(substr($buffer, 0, self::CHUNK_SIZE));
                    $buffer = substr($buffer, self::CHUNK_SIZE);
                }
            }
            if ($buffer !== '' || $index === 0) {
                $writeChunk($buffer);
            }

            if ($written !== $size || $index !== self::chunkCount($size)) {
                throw new RuntimeException('Less data than expected while encrypting ' . $path);
            }
            fflush($out);
        } catch (\Throwable $e) {
            fclose($out);
            @unlink($path);
            throw $e;
        }

        fclose($out);
    }

    /**
     * Decrypt a file in place (used to turn encryption off).
     *
     * Returns false, leaving the file encrypted, when its content itself
     * starts with the magic (a user's file that was wrapped by
     * protectUserFile): decrypted, it would be taken for one of ours.
     *
     * $links are other names of the same file, as for encryptFile().
     *
     * @param list<string> $links
     */
    public function decryptFile(string $path, array $links = []): bool
    {
        $lock = @fopen($path, 'rb');
        if (!$lock) {
            throw new RuntimeException('Cannot open file for decryption: ' . $path);
        }

        flock($lock, LOCK_EX);
        try {
            $stat = fstat($lock);
            if (!self::sameFile($path, $stat) || fread($lock, strlen(self::MAGIC)) !== self::MAGIC) {
                return true;
            }

            $reader = $this->open($path);
            try {
                if ($reader->read(0, strlen(self::MAGIC)) === self::MAGIC) {
                    Log::warning('Left encrypted: its content starts like an encrypted Erugo file', ['path' => $path]);
                    return false;
                }

                $links = array_values(array_filter($links, fn ($link) => $link !== $path && self::sameFile($link, $stat)));

                $tmp = $path . '.dec-' . bin2hex(random_bytes(4));
                $out = @fopen($tmp, 'xb');
                if (!$out) {
                    throw new RuntimeException('Cannot create decrypted file: ' . $path);
                }
                try {
                    foreach ($reader->chunks(0, $reader->size()) as $data) {
                        if (fwrite($out, $data) !== strlen($data)) {
                            throw new RuntimeException('Write failed while decrypting ' . $path);
                        }
                    }
                    fflush($out);
                } catch (\Throwable $e) {
                    fclose($out);
                    @unlink($tmp);
                    throw $e;
                }
                fclose($out);
            } finally {
                $reader->close();
            }

            self::swapIn($tmp, $path, $stat, $links);

            return true;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * A reader of the encrypted file at $path, or of $handle when the file
     * is already open (the reader then owns the handle).
     *
     * @param resource|null $handle
     */
    public function open(string $path, $handle = null): EncryptedFileReader
    {
        return new EncryptedFileReader($path, $this->requireKey(), fn (string $key) => $this->keyId($key), $handle);
    }

    /**
     * Throw unless the encrypted file at $path opens with this key and its
     * first chunk authenticates. A file that fails was encrypted with
     * another key, or is damaged: there is no telling which.
     *
     * @throws RuntimeException
     */
    public function checkReadable(string $path): void
    {
        $reader = $this->open($path);
        try {
            $reader->authenticate();
        } finally {
            $reader->close();
        }
    }

    public static function chunkCount(int $size): int
    {
        // An empty file still has one (empty) authenticated chunk.
        return max(1, intdiv($size + self::CHUNK_SIZE - 1, self::CHUNK_SIZE));
    }

    public static function encryptedSize(int $size): int
    {
        return self::HEADER_SIZE + $size + self::chunkCount($size) * self::TAG_SIZE;
    }

    /**
     * Generate a key suitable for STORAGE_ENCRYPTION_KEY.
     */
    public static function generateKey(): string
    {
        return base64_encode(random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES));
    }

    private function key(): ?string
    {
        if ($this->key !== null) {
            return $this->key;
        }

        $raw = (string) config('app.storage_encryption_key', '');
        if (str_starts_with($raw, 'base64:')) {
            $raw = substr($raw, 7);
        }

        $decoded = base64_decode(trim($raw), true);
        if ($decoded === false || strlen($decoded) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
            return null;
        }

        // Use a sub-key dedicated to file encryption.
        return $this->key = sodium_crypto_kdf_derive_from_key(
            SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES,
            1,
            'erugofil',
            $decoded
        );
    }

    private function requireKey(): string
    {
        $key = $this->key();
        if ($key === null) {
            throw new RuntimeException('STORAGE_ENCRYPTION_KEY is missing or invalid (expected 32 bytes, base64).');
        }

        return $key;
    }

    private function keyId(string $key): string
    {
        return substr(hash('sha256', 'erugo-key-id' . $key, true), 0, 8);
    }

    /** @param resource $handle */
    public static function readExactly($handle, int $length): string
    {
        $data = '';
        while (strlen($data) < $length && !feof($handle)) {
            $part = fread($handle, $length - strlen($data));
            if ($part === false || $part === '') {
                break;
            }
            $data .= $part;
        }

        if (strlen($data) !== $length) {
            throw new RuntimeException('Unexpected end of file');
        }

        return $data;
    }
}
