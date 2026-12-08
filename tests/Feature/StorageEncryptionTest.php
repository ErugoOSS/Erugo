<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\SettingsService;
use App\Services\StorageEncryption;
use App\Services\ZipEntryReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StorageEncryptionTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.storage_encryption_key' => base64_encode(str_repeat("\x42", 32))]);
        $this->dir = sys_get_temp_dir() . '/erugo-enc-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*'));
        rmdir($this->dir);
        parent::tearDown();
    }

    private function encryption(): StorageEncryption
    {
        return app(StorageEncryption::class);
    }

    private function writeFile(string $name, string $content): string
    {
        file_put_contents($this->dir . '/' . $name, $content);

        return $this->dir . '/' . $name;
    }

    private function setEnabled(string $value): void
    {
        Setting::where('key', StorageEncryption::SETTING_ENABLED)->update(['value' => $value]);
        app(SettingsService::class)->clearCache();
    }

    public function test_round_trip_and_sizes(): void
    {
        $chunk = StorageEncryption::CHUNK_SIZE;
        foreach ([0, 1, 1000, $chunk, $chunk + 1, 3 * $chunk + 12345] as $size) {
            $content = $size > 0 ? random_bytes($size) : '';
            $path = $this->writeFile("file-{$size}.bin", $content);
            $this->assertSame($size, StorageEncryption::plainSize($path));

            $this->encryption()->encryptFile($path);
            $this->assertTrue(StorageEncryption::isEncrypted($path));
            clearstatcache(true, $path);
            $this->assertSame(StorageEncryption::encryptedSize($size), filesize($path));
            $this->assertSame($size, StorageEncryption::plainSize($path));

            $this->encryption()->decryptFile($path);
            $this->assertSame($content, file_get_contents($path));
        }
    }

    public function test_stream_reads_and_seeks_the_plaintext(): void
    {
        $content = random_bytes(2 * StorageEncryption::CHUNK_SIZE + 500);
        $path = $this->writeFile('stream.bin', $content);
        $this->encryption()->encryptFile($path);

        $stream = $this->encryption()->openStream($path);
        $this->assertSame($content, stream_get_contents($stream));

        $offset = StorageEncryption::CHUNK_SIZE - 10;
        $this->assertSame(0, fseek($stream, $offset));
        $this->assertSame(substr($content, $offset, 20), stream_get_contents($stream, 20));
        fclose($stream);

        $this->assertSame(hash('crc32b', $content), $this->hashStream($this->encryption()->openStream($path)));
    }

    public function test_stream_of_a_plain_file(): void
    {
        $stream = $this->encryption()->openStream($this->writeFile('plain.txt', 'hello'));
        $this->assertSame('hello', stream_get_contents($stream));
        fclose($stream);
    }

    public function test_the_wrapper_opens_nothing_without_a_reader(): void
    {
        fclose($this->encryption()->openStream($this->encrypted('a.txt', 'a')));

        $this->assertFalse(@fopen('erugoenc://' . $this->dir . '/a.txt', 'rb'));
    }

    public function test_tampering_and_truncation_are_detected(): void
    {
        $path = $this->encrypted('t.bin', random_bytes(5000));
        $bytes = file_get_contents($path);

        $bytes[100] = chr(ord($bytes[100]) ^ 1);
        file_put_contents($path, $bytes);
        $this->assertReadFails($path);

        file_put_contents($path, substr($bytes, 0, -1));
        $this->assertReadFails($path);
    }

    public function test_another_key_is_refused(): void
    {
        $path = $this->encrypted('k.bin', 'secret');
        config(['app.storage_encryption_key' => base64_encode(str_repeat("\x43", 32))]);
        $this->app->forgetInstance(StorageEncryption::class);

        $this->assertReadFails($path);
    }

    public function test_enabled_needs_both_the_setting_and_a_key(): void
    {
        $this->assertFalse($this->encryption()->isEnabled());

        $this->setEnabled('true');
        $this->assertTrue($this->encryption()->isEnabled());

        config(['app.storage_encryption_key' => 'not-a-key']);
        $this->assertFalse((new StorageEncryption(app(SettingsService::class)))->isEnabled());
        $this->assertTrue((new StorageEncryption(app(SettingsService::class)))->isMisconfigured());
    }

    public function test_reads_a_file_written_by_erugo_security(): void
    {
        config(['app.storage_encryption_key' => base64_encode(str_repeat('k', 32))]);
        $path = $this->writeFile('fork.bin', base64_decode('RVJVR09FTkMBAAAAABAAAAAAAAAAAAAaRnYg3zPN7St6wZe/pxHkwe0GlOxzF08Sa12GjgAr1d5z/SHTBg+y6QCipyRhsHbf3f9HVYLSuGTgPGogaOTWQAWC'));

        $stream = $this->encryption()->openStream($path);
        $this->assertSame("written by erugo-security\n", stream_get_contents($stream));
        fclose($stream);
    }

    public function test_reads_an_entry_of_an_encrypted_zip(): void
    {
        $path = $this->dir . '/share.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        $zip->addFromString('folder/a.txt', str_repeat('abc', 1000));
        $zip->close();
        $this->encryption()->encryptFile($path);

        $reader = new ZipEntryReader($this->encryption()->open($path));
        $entry = $reader->find('folder/a.txt');
        $this->assertSame(str_repeat('abc', 1000), implode('', iterator_to_array($reader->stream($entry), false)));
    }

    public function test_a_file_with_another_chunk_size_is_refused(): void
    {
        // Authentic under the key, but not in the 1 MiB chunks of the format.
        $key = sodium_crypto_kdf_derive_from_key(32, 1, 'erugofil', str_repeat("\x42", 32));
        $content = random_bytes(10000);
        $chunkSize = 4096;
        $header = StorageEncryption::MAGIC . chr(1) . "\0\0\0" . pack('N', $chunkSize) . pack('J', strlen($content))
            . random_bytes(16) . substr(hash('sha256', 'erugo-key-id' . $key, true), 0, 8);
        $bytes = $header;
        foreach (str_split($content, $chunkSize) as $index => $plain) {
            $packed = pack('J', $index);
            $bytes .= sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, $header . $packed, substr($header, 24, 16) . $packed, $key);
        }
        $path = $this->writeFile('chunks.bin', $bytes);

        $this->assertReadFails($path);
    }

    private function encrypted(string $name, string $content): string
    {
        $path = $this->writeFile($name, $content);
        $this->encryption()->encryptFile($path);

        return $path;
    }

    /** @param resource $stream */
    private function hashStream($stream): string
    {
        $hash = hash_init('crc32b');
        hash_update_stream($hash, $stream);
        fclose($stream);

        return hash_final($hash);
    }

    private function assertReadFails(string $path): void
    {
        // fail() throws a RuntimeException too, so it can't be in the try.
        try {
            $reader = $this->encryption()->open($path);
            $reader->read(0, $reader->size());
        } catch (\RuntimeException $e) {
            $this->addToAssertionCount(1);
            return;
        }
        $this->fail('The file was read');
    }
}
