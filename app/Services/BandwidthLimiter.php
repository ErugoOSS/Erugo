<?php

namespace App\Services;

use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

class BandwidthLimiter
{
    /**
     * Stream a file with single-range support and an aggregate bandwidth cap.
     * The schedule is shared between PHP-FPM workers through a locked state file.
     */
    public function fileResponse(
        string $path,
        string $downloadName,
        int $bytesPerSecond,
        string $limiterKey,
        ?string $mimeType = null,
        ?string $etag = null
    ): Response {
        clearstatcache(true, $path);
        $size = filesize($path);
        if ($size === false) {
            abort(404);
        }

        $size = (int) $size;
        $start = 0;
        $end = max(0, $size - 1);
        $status = 200;
        $rangeHeader = request()->header('Range');

        if ($rangeHeader !== null && $rangeHeader !== '' && (!request()->hasHeader('If-Range') || request()->header('If-Range') === $etag)) {
            $range = $this->parseRange($rangeHeader, $size);
            if ($range === null) {
                return new Response('', 416, [
                    'Accept-Ranges' => 'bytes',
                    'Content-Range' => 'bytes */' . $size,
                    'Cache-Control' => 'private, no-store, no-transform',
                ]);
            }

            [$start, $end] = $range;
            $status = 206;
        }

        $length = $size === 0 ? 0 : ($end - $start + 1);
        $mimeType = $mimeType ?: (mime_content_type($path) ?: 'application/octet-stream');
        $fallbackName = $this->asciiFallback($downloadName);

        $headers = [
            'Content-Type' => $mimeType,
            'Content-Disposition' => HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_ATTACHMENT,
                $downloadName,
                $fallbackName
            ),
            'Content-Length' => (string) $length,
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'private, no-store, no-transform',
            'X-Accel-Buffering' => 'no',
            'X-Erugo-Bandwidth-Limit' => (string) $bytesPerSecond,
        ];

        if ($etag !== null) $headers['ETag'] = $etag;

        if ($status === 206) {
            $headers['Content-Range'] = "bytes {$start}-{$end}/{$size}";
        }

        if (request()->isMethod('HEAD')) {
            return new Response('', $status, $headers);
        }

        return response()->stream(function () use (
            $path,
            $start,
            $length,
            $bytesPerSecond,
            $limiterKey
        ) {
            @set_time_limit(0);
            ignore_user_abort(false);

            $handle = fopen($path, 'rb');
            if ($handle === false) {
                return;
            }

            if ($start > 0 && fseek($handle, $start) !== 0) {
                fclose($handle);
                return;
            }

            $remaining = $length;
            $chunkSize = $this->chunkSizeForRate($bytesPerSecond);

            try {
                while ($remaining > 0 && !feof($handle)) {
                    if (connection_aborted()) {
                        break;
                    }

                    $readLength = min($chunkSize, $remaining);
                    $data = fread($handle, $readLength);
                    if ($data === false || $data === '') {
                        break;
                    }

                    $actualLength = strlen($data);
                    $this->waitForSlot($limiterKey, $actualLength, $bytesPerSecond);

                    if (connection_aborted()) {
                        break;
                    }

                    echo $data;
                    flush();
                    $remaining -= $actualLength;
                }
            } finally {
                fclose($handle);
            }
        }, $status, $headers);
    }

    /**
     * Reserve a transmission slot for a chunk. Multiple workers using the same
     * key share one serial schedule, giving an aggregate rather than per-worker cap.
     */
    public function waitForSlot(string $limiterKey, int $bytes, int $bytesPerSecond): void
    {
        if ($bytes <= 0 || $bytesPerSecond <= 0) {
            return;
        }

        $directory = storage_path('app/rate-limits');
        if (!is_dir($directory) && !@mkdir($directory, 0770, true) && !is_dir($directory)) {
            $this->sleepForBytes($bytes, $bytesPerSecond);
            return;
        }

        $statePath = $directory . '/' . hash('sha256', $limiterKey) . '.json';
        $handle = @fopen($statePath, 'c+');

        if ($handle === false) {
            $this->sleepForBytes($bytes, $bytesPerSecond);
            return;
        }

        $delaySeconds = 0.0;
        $locked = false;

        try {
            $locked = flock($handle, LOCK_EX);
            if (!$locked) {
                $this->sleepForBytes($bytes, $bytesPerSecond);
                return;
            }

            rewind($handle);
            $raw = stream_get_contents($handle);
            $state = $raw ? json_decode($raw, true) : [];

            $now = microtime(true);
            $nextAvailableAt = isset($state['next_available_at'])
                ? (float) $state['next_available_at']
                : $now;

            if (!is_finite($nextAvailableAt) || $nextAvailableAt < $now) {
                $nextAvailableAt = $now;
            }

            $slotAt = $nextAvailableAt;
            $nextAvailableAt = $slotAt + ($bytes / $bytesPerSecond);
            $delaySeconds = max(0.0, $slotAt - $now);

            rewind($handle);
            ftruncate($handle, 0);
            fwrite($handle, json_encode([
                'next_available_at' => $nextAvailableAt,
                'updated_at' => $now,
            ], JSON_UNESCAPED_SLASHES));
            fflush($handle);
        } finally {
            if ($locked) {
                flock($handle, LOCK_UN);
            }
            fclose($handle);
        }

        if ($delaySeconds > 0) {
            $this->sleepSeconds($delaySeconds);
        }
    }

    private function parseRange(string $header, int $size): ?array
    {
        if ($size <= 0 || str_contains($header, ',')) {
            return null;
        }

        if (!preg_match('/^bytes=(\d*)-(\d*)$/i', trim($header), $matches)) {
            return null;
        }

        $startText = $matches[1];
        $endText = $matches[2];

        if ($startText === '' && $endText === '') {
            return null;
        }

        if ($startText === '') {
            $suffixLength = (int) $endText;
            if ($suffixLength <= 0) {
                return null;
            }

            $start = max(0, $size - $suffixLength);
            return [$start, $size - 1];
        }

        $start = (int) $startText;
        if ($start < 0 || $start >= $size) {
            return null;
        }

        $end = $endText === '' ? $size - 1 : min((int) $endText, $size - 1);
        if ($end < $start) {
            return null;
        }

        return [$start, $end];
    }

    private function chunkSizeForRate(int $bytesPerSecond): int
    {
        // Roughly 125 ms of traffic; bounded to avoid tiny reads and large bursts.
        return max(16 * 1024, min(256 * 1024, (int) ceil($bytesPerSecond / 8)));
    }

    private function asciiFallback(string $filename): string
    {
        // HeaderUtils requires an ASCII-only fallback. Do not depend on iconv:
        // the production Alpine image does not install the PHP iconv extension.
        $fallback = preg_replace('/[^\x20-\x7E]/', '_', $filename);
        $fallback = is_string($fallback) ? $fallback : 'download';
        $fallback = str_replace(['%', '/', '\\'], '_', $fallback);
        $fallback = trim($fallback);

        return $fallback !== '' ? $fallback : 'download';
    }

    private function sleepForBytes(int $bytes, int $bytesPerSecond): void
    {
        $this->sleepSeconds($bytes / $bytesPerSecond);
    }

    private function sleepSeconds(float $seconds): void
    {
        $remaining = max(0.0, $seconds);
        while ($remaining > 0) {
            $slice = min($remaining, 1.0);
            usleep((int) ceil($slice * 1_000_000));
            $remaining -= $slice;
        }
    }

    public function emit(string $bytes, string $key, int $rate): void
    {
        if ($rate <= 0) {
            echo $bytes;
            flush();
            return;
        }
        $chunk = $this->chunkSizeForRate($rate);
        for ($offset = 0, $length = strlen($bytes); $offset < $length; $offset += $chunk) {
            if (connection_aborted()) return;
            $part = substr($bytes, $offset, $chunk);
            $this->waitForSlot($key, strlen($part), $rate);
            if (connection_aborted()) return;
            echo $part;
            flush();
        }
    }
}
