<?php

namespace App\Services;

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
 * protectUserFile(), which encrypts such a file over again.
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
        if (!self::isEncrypted($path)) {
            $handle = fopen($path, 'rb');
        } else {
            EncryptedStream::register();
            $context = stream_context_create([EncryptedStream::PROTOCOL => ['reader' => $this->open($path)]]);
            $handle = fopen(EncryptedStream::PROTOCOL . '://file', 'rb', false, $context);
        }

        if (!$handle) {
            throw new RuntimeException('Cannot open file: ' . $path);
        }

        return $handle;
    }

    /**
     * Encrypt a file in place (written to a temporary file, then renamed).
     * Already encrypted files are left alone: only for files this server
     * wrote. Content from a user goes through protectUserFile().
     */
    public function encryptFile(string $path): void
    {
        if (self::isEncrypted($path)) {
            return;
        }

        $this->encrypt($path);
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
            $this->encrypt($path);
            return;
        }

        if ($this->isEnabled()) {
            $this->encrypt($path);
        }
    }

    private function encrypt(string $path): void
    {
        $this->requireKey();
        clearstatcache(true, $path);
        $size = filesize($path);
        if ($size === false) {
            throw new RuntimeException('Cannot read file size: ' . $path);
        }

        $in = fopen($path, 'rb');
        if (!$in) {
            throw new RuntimeException('Cannot open file for encryption: ' . $path);
        }

        $tmp = $path . '.enc-tmp';
        @unlink($tmp);
        try {
            $this->writeEncrypted($tmp, $size, (static function () use ($in, $size) {
                for ($done = 0; $done < $size; $done += self::CHUNK_SIZE) {
                    yield self::readExactly($in, min(self::CHUNK_SIZE, $size - $done));
                }
            })());
        } finally {
            fclose($in);
        }

        if (!rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('Cannot replace file with its encrypted version: ' . $path);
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
     */
    public function decryptFile(string $path): bool
    {
        if (!self::isEncrypted($path)) {
            return true;
        }

        $reader = $this->open($path);
        if ($reader->read(0, strlen(self::MAGIC)) === self::MAGIC) {
            $reader->close();
            Log::warning('Left encrypted: its content starts like an encrypted Erugo file', ['path' => $path]);
            return false;
        }

        $tmp = $path . '.dec-tmp';
        $out = fopen($tmp, 'wb');
        try {
            foreach ($reader->chunks(0, $reader->size()) as $data) {
                fwrite($out, $data);
            }
        } catch (\Throwable $e) {
            fclose($out);
            @unlink($tmp);
            throw $e;
        }
        fclose($out);
        $reader->close();

        if (!rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('Cannot replace file with its decrypted version: ' . $path);
        }

        return true;
    }

    public function open(string $path): EncryptedFileReader
    {
        return new EncryptedFileReader($path, $this->requireKey(), fn (string $key) => $this->keyId($key));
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
