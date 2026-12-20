<?php

namespace App\Support;

/**
 * Writes a zip of files as it is sent, without building it on disk first and
 * without compressing anything.
 *
 * Every byte of the zip can be worked out before any of it is sent: the file
 * names, sizes and dates fix the layout, and so the total size is known up
 * front and a browser can show real progress.
 *
 * When the CRC32 of every file is known too, the same input always gives the
 * same bytes. That is what lets a broken download carry on where it stopped:
 * send() can start at any offset. A file whose CRC32 isn't known yet is
 * hashed as it goes out and its CRC32 written after its data. Such a zip can
 * only be sent whole, from the start.
 *
 * How a file is stored depends on which case it is:
 *
 *  - CRC32 known: method 0 (stored), sizes and CRC32 in the header before the
 *    data. The plainest zip there is, and the data is the file byte for byte.
 *  - CRC32 not known: the data goes out as deflate "stored" blocks (5 bytes
 *    of framing for every 65535 bytes, no compression) with the CRC32 in a
 *    data descriptor after it. A stored entry with a data descriptor can't be
 *    read front to back, because nothing says where the data ends; deflate
 *    marks its own end, so tools that read that way (macOS Archive Utility,
 *    bsdtar) still work.
 *
 * Files of 4 GB and over, and zips past 4 GB or 65535 files, use zip64.
 */
class StoredZip
{
    private const MAX_32 = 0xFFFFFFFF;
    private const DEFLATE_BLOCK = 65535;
    private const CHUNK = 262144;

    /** @var list<array{name:string,size:int,crc:?int,mtime:int,path:?string,open:?\Closure,seekable:bool,dataSize:int,zip64:bool,offset:int}> */
    private array $entries = [];

    /** Offset of the central directory, which is also the size of everything before it. */
    private int $directoryOffset = 0;

    /** CRC32s worked out while sending, by entry index. */
    private array $computedCrcs = [];

    /**
     * @param iterable<array{name:string,size:int,crc?:?int,mtime?:int,path?:string,open?:\Closure,seekable?:bool}> $entries
     *   name      Path inside the zip, forward slashes, unique.
     *   size      Size in bytes.
     *   crc       CRC32 as an unsigned integer, or null if not known.
     *   mtime     Unix time for the entry's date.
     *   path      File to read, or
     *   open      a function returning a stream to read (not seekable is fine).
     *   seekable  The stream from "open" can be positioned with fseek(), so
     *             a resumed download doesn't read its way to where it starts.
     */
    public function __construct(iterable $entries)
    {
        $offset = 0;
        foreach ($entries as $entry) {
            $size = (int) $entry['size'];
            $crc = $entry['crc'] ?? null;
            $dataSize = $crc === null ? $size + 5 * max(1, intdiv($size + self::DEFLATE_BLOCK - 1, self::DEFLATE_BLOCK)) : $size;

            $entry = [
                'name' => (string) $entry['name'],
                'size' => $size,
                'crc' => $crc === null ? null : (int) $crc,
                'mtime' => (int) ($entry['mtime'] ?? 0),
                'path' => $entry['path'] ?? null,
                'open' => $entry['open'] ?? null,
                'seekable' => (bool) ($entry['seekable'] ?? false),
                'dataSize' => $dataSize,
                'zip64' => $dataSize >= self::MAX_32,
                'offset' => $offset,
            ];

            if (strlen($entry['name']) > 0xFFFF) {
                throw new \InvalidArgumentException('Zip entry name is too long');
            }

            $offset += strlen($this->localHeader($entry)) + $dataSize + $this->descriptorSize($entry);
            $this->entries[] = $entry;
        }

        $this->directoryOffset = $offset;
    }

    public function count(): int
    {
        return count($this->entries);
    }

    /** Size of the whole zip in bytes. */
    public function size(): int
    {
        $directory = 0;
        foreach ($this->entries as $entry) {
            $directory += 46 + strlen($entry['name']) + strlen($this->directoryExtra($entry));
        }

        return $this->directoryOffset + $directory + ($this->needsZip64End($directory) ? 76 : 0) + 22;
    }

    /** True when any part of the zip can be sent on its own. */
    public function resumable(): bool
    {
        foreach ($this->entries as $entry) {
            if ($entry['crc'] === null) {
                return false;
            }
        }

        return true;
    }

    /** The same for two zips exactly when their bytes are the same. */
    public function fingerprint(): string
    {
        $parts = [];
        foreach ($this->entries as $entry) {
            $parts[] = [$entry['name'], $entry['size'], $entry['crc'], $entry['mtime']];
        }

        return sha1(json_encode($parts));
    }

    /**
     * CRC32s that send() had to work out, by position in the list the zip
     * was made from. Only filled once the whole zip has gone out.
     *
     * @return array<int, int>
     */
    public function computedCrcs(): array
    {
        return $this->computedCrcs;
    }

    /**
     * Send bytes $start to $end of the zip (both included). A zip that isn't
     * resumable is always sent whole.
     *
     * @param \Closure(string):void|null $write Where the bytes go. Echoes by default.
     * @param \Closure():bool|null $stop Asked between chunks; return true to give up.
     */
    public function send(int $start = 0, ?int $end = null, ?\Closure $write = null, ?\Closure $stop = null): void
    {
        $last = $this->size() - 1;
        if (!$this->resumable()) {
            $start = 0;
            $end = $last;
        }
        $end = $end === null ? $last : min($end, $last);
        $write ??= static function (string $bytes): void {
            echo $bytes;
        };
        $stop ??= static fn (): bool => false;

        $crcs = [];
        foreach ($this->entries as $index => $entry) {
            $position = $entry['offset'];
            if ($position > $end) {
                return;
            }

            $position = $this->sendString($this->localHeader($entry), $position, $start, $end, $write);

            if ($entry['crc'] === null) {
                $crcs[$index] = $this->sendFramed($entry, $write, $stop);
                if ($crcs[$index] === null) {
                    return;
                }
                $write($this->descriptor($entry, $crcs[$index]));
            } elseif (!$this->sendStored($entry, $position, $start, $end, $write, $stop)) {
                return;
            }
        }

        $this->sendString($this->directory($crcs), $this->directoryOffset, $start, $end, $write);

        if ($end === $last) {
            $this->computedCrcs = $crcs;
        }
    }

    /** Write the part of $bytes, which sits at $position in the zip, that falls inside the range. */
    private function sendString(string $bytes, int $position, int $start, int $end, \Closure $write): int
    {
        $length = strlen($bytes);
        $from = max($start, $position) - $position;
        $to = min($end, $position + $length - 1) - $position;
        if ($to >= $from) {
            $write($from === 0 && $to === $length - 1 ? $bytes : substr($bytes, $from, $to - $from + 1));
        }

        return $position + $length;
    }

    /** A file's bytes as they are. False if the caller should stop. */
    private function sendStored(array $entry, int $position, int $start, int $end, \Closure $write, \Closure $stop): bool
    {
        $from = max($start, $position) - $position;
        $to = min($end, $position + $entry['size'] - 1) - $position;
        if ($to < $from) {
            return true;
        }

        $stream = $this->open($entry, $from);
        try {
            $left = $to - $from + 1;
            while ($left > 0) {
                if ($stop()) {
                    return false;
                }
                $bytes = fread($stream, min(self::CHUNK, $left));
                if ($bytes === false || $bytes === '') {
                    throw new \RuntimeException('Ran out of data reading ' . $entry['name']);
                }
                $left -= strlen($bytes);
                $write($bytes);
            }
        } finally {
            fclose($stream);
        }

        return true;
    }

    /**
     * A file's bytes in deflate stored blocks, hashing them on the way.
     * Returns the CRC32, or null if the caller should stop.
     */
    private function sendFramed(array $entry, \Closure $write, \Closure $stop): ?int
    {
        $hash = hash_init('crc32b');
        $left = $entry['size'];

        if ($left === 0) {
            $write("\x01\x00\x00\xFF\xFF");
            return 0;
        }

        $stream = $this->open($entry, 0);
        try {
            while ($left > 0) {
                if ($stop()) {
                    return null;
                }
                $want = min(self::DEFLATE_BLOCK, $left);
                $block = '';
                while (strlen($block) < $want) {
                    $bytes = fread($stream, $want - strlen($block));
                    if ($bytes === false || $bytes === '') {
                        throw new \RuntimeException('Ran out of data reading ' . $entry['name']);
                    }
                    $block .= $bytes;
                }
                $left -= $want;
                hash_update($hash, $block);
                $write(($left === 0 ? "\x01" : "\x00") . pack('vv', $want, $want ^ 0xFFFF) . $block);
            }
        } finally {
            fclose($stream);
        }

        return hexdec(hash_final($hash));
    }

    /** @return resource */
    private function open(array $entry, int $skip)
    {
        $stream = $entry['open'] ? ($entry['open'])() : @fopen((string) $entry['path'], 'rb');
        if (!is_resource($stream)) {
            throw new \RuntimeException('Could not open ' . $entry['name']);
        }

        $seekable = !$entry['open'] || $entry['seekable'];
        if ($skip > 0 && (!$seekable || fseek($stream, $skip) !== 0)) {
            // Not seekable (a stream out of another zip, say): read past it.
            while ($skip > 0) {
                $bytes = fread($stream, min(self::CHUNK, $skip));
                if ($bytes === false || $bytes === '') {
                    fclose($stream);
                    throw new \RuntimeException('Ran out of data reading ' . $entry['name']);
                }
                $skip -= strlen($bytes);
            }
        }

        return $stream;
    }

    private function flags(array $entry): int
    {
        // Bit 11: names are UTF-8. Bit 3: CRC32 and sizes follow the data.
        return 0x0800 | ($entry['crc'] === null ? 0x0008 : 0);
    }

    private function method(array $entry): int
    {
        return $entry['crc'] === null ? 8 : 0;
    }

    /** MS-DOS time and date, which is what a zip keeps. */
    private function dosTime(int $mtime): string
    {
        [$year, $month, $day, $hour, $minute, $second] = array_map('intval', explode(' ', gmdate('Y n j G i s', $mtime)));
        if ($year < 1980) {
            [$year, $month, $day, $hour, $minute, $second] = [1980, 1, 1, 0, 0, 0];
        } elseif ($year > 2107) {
            [$year, $month, $day, $hour, $minute, $second] = [2107, 12, 31, 23, 59, 58];
        }

        return pack('vv', ($hour << 11) | ($minute << 5) | ($second >> 1), (($year - 1980) << 9) | ($month << 5) | $day);
    }

    private function localHeader(array $entry): string
    {
        $known = $entry['crc'] !== null;
        $extra = '';
        if ($entry['zip64']) {
            $extra = pack('vvPP', 0x0001, 16, $known ? $entry['size'] : 0, $known ? $entry['dataSize'] : 0);
        }
        // With the CRC32 still to come, the sizes wait for the data descriptor too.
        $size32 = $entry['zip64'] ? self::MAX_32 : ($known ? $entry['size'] : 0);

        return pack('Vvvv', 0x04034b50, $entry['zip64'] ? 45 : 20, $this->flags($entry), $this->method($entry))
            . $this->dosTime($entry['mtime'])
            . pack('VVVvv', $known ? $entry['crc'] : 0, $size32, $size32, strlen($entry['name']), strlen($extra))
            . $entry['name']
            . $extra;
    }

    private function descriptorSize(array $entry): int
    {
        if ($entry['crc'] !== null) {
            return 0;
        }

        return $entry['zip64'] ? 24 : 16;
    }

    private function descriptor(array $entry, int $crc): string
    {
        return pack('VV', 0x08074b50, $crc)
            . ($entry['zip64'] ? pack('PP', $entry['dataSize'], $entry['size']) : pack('VV', $entry['dataSize'], $entry['size']));
    }

    /** The zip64 part of a central directory entry: only the values that don't fit in 32 bits. */
    private function directoryExtra(array $entry): string
    {
        $values = '';
        if ($entry['zip64']) {
            $values .= pack('PP', $entry['size'], $entry['dataSize']);
        }
        if ($entry['offset'] >= self::MAX_32) {
            $values .= pack('P', $entry['offset']);
        }

        return $values === '' ? '' : pack('vv', 0x0001, strlen($values)) . $values;
    }

    private function needsZip64End(int $directorySize): bool
    {
        return count($this->entries) >= 0xFFFF || $this->directoryOffset >= self::MAX_32 || $directorySize >= self::MAX_32;
    }

    /** The central directory and the records that end the zip. */
    private function directory(array $crcs): string
    {
        $directory = '';
        foreach ($this->entries as $index => $entry) {
            $extra = $this->directoryExtra($entry);
            $zip64 = $extra !== '';

            $directory .= pack('Vvvvv', 0x02014b50, (3 << 8) | 45, $zip64 ? 45 : 20, $this->flags($entry), $this->method($entry))
                . $this->dosTime($entry['mtime'])
                . pack(
                    'VVVvvvvvVV',
                    $entry['crc'] ?? $crcs[$index] ?? 0,
                    $entry['zip64'] ? self::MAX_32 : $entry['dataSize'],
                    $entry['zip64'] ? self::MAX_32 : $entry['size'],
                    strlen($entry['name']),
                    strlen($extra),
                    0,
                    0,
                    0,
                    0100644 << 16,
                    min($entry['offset'], self::MAX_32)
                )
                . $entry['name']
                . $extra;
        }

        $count = count($this->entries);
        $size = strlen($directory);
        $end = '';

        if ($this->needsZip64End($size)) {
            $end .= pack('VPvvVVPPPP', 0x06064b50, 44, (3 << 8) | 45, 45, 0, 0, $count, $count, $size, $this->directoryOffset);
            $end .= pack('VVPV', 0x07064b50, 0, $this->directoryOffset + $size, 1);
        }

        $end .= pack(
            'VvvvvVVv',
            0x06054b50,
            0,
            0,
            min($count, 0xFFFF),
            min($count, 0xFFFF),
            min($size, self::MAX_32),
            min($this->directoryOffset, self::MAX_32),
            0
        );

        return $directory . $end;
    }
}
