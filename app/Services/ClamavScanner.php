<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ClamavScanner
{
    private const DEFAULT_MAX_SCAN_BYTES = 1900000000;

    /**
     * Scan a file that lives under storage/app using the ClamAV REST API.
     *
     * Files larger than CLAMAV_MAX_FILE_SIZE_BYTES are accepted without a
     * ClamAV request. This prevents known ClamAV/REST API size limits from
     * turning otherwise valid large Erugo shares into failed uploads.
     *
     * @param  string  $storagePath  Path relative to storage/app
     * @return bool                  true = clean or intentionally skipped
     */
    public function scanPath(string $storagePath): bool
    {
        return in_array($this->scanResult($storagePath), ['clean', 'skipped'], true);
    }

    public function scanResult(string $storagePath): string
    {
        $url = (string) config('services.clamav.url', env('CLAMAV_URL', ''));
        $configuredMaxScanBytes = config(
            'services.clamav.max_file_size_bytes',
            env('CLAMAV_MAX_FILE_SIZE_BYTES', self::DEFAULT_MAX_SCAN_BYTES)
        );
        $maxScanBytes = filter_var($configuredMaxScanBytes, FILTER_VALIDATE_INT);

        // The large-file bypass is a safety requirement, not an optional
        // optimization. Blank, invalid, zero, or negative configuration must
        // not accidentally send multi-gigabyte files to ClamAV.
        if ($maxScanBytes === false || $maxScanBytes <= 0) {
            $maxScanBytes = self::DEFAULT_MAX_SCAN_BYTES;
        }

        if (!$url) {
            Log::warning('ClamAV URL not configured, skipping AV scan.', [
                'storage_path' => $storagePath,
            ]);

            return 'clean';
        }

        $absolutePath = storage_path('app/' . ltrim($storagePath, '/'));

        if (!is_file($absolutePath) || !is_readable($absolutePath)) {
            Log::error('ClamAV scan: file not readable.', [
                'absolute_path' => $absolutePath,
            ]);

            return 'unavailable';
        }

        clearstatcache(true, $absolutePath);
        $fileSize = @filesize($absolutePath);

        if ($fileSize !== false && $fileSize > $maxScanBytes) {
            Log::warning('ClamAV scan skipped: file exceeds configured scan-size limit.', [
                'storage_path' => $storagePath,
                'absolute_path' => $absolutePath,
                'file_size_bytes' => $fileSize,
                'max_scan_bytes' => $maxScanBytes,
            ]);

            return 'skipped';
        }

        $handle = @fopen($absolutePath, 'rb');
        if ($handle === false) {
            Log::error('ClamAV scan: fopen failed.', [
                'absolute_path' => $absolutePath,
            ]);

            return 'unavailable';
        }

        try {
            Log::info('ClamAV scan: sending file to scanner.', [
                'file_size_bytes' => $fileSize,
            ]);

            $response = Http::timeout(max(5, min(600, (int) config('services.clamav.timeout', 120))))
                ->connectTimeout(5)
                ->attach('FILES', $handle, basename($absolutePath))
                ->post($url);

            if (!$response->successful()) {
                Log::error('ClamAV scan HTTP error', [
                    'status' => $response->status(),
                ]);

                return 'unavailable';
            }

            $json = $response->json();
            $results = $json['data']['result'] ?? null;
            if (!is_array($json) || (array_key_exists('success', $json) && $json['success'] !== true) || !is_array($results) || count($results) === 0) {
                Log::error('ClamAV returned no valid result.');
                return 'invalid_response';
            }

            foreach ($results as $fileResult) {
                if (!is_array($fileResult) || !array_key_exists('is_infected', $fileResult) || !in_array($fileResult['is_infected'], [true, false, 1, 0, '1', '0'], true)) {
                    Log::error('ClamAV returned an invalid infection status.');
                    return 'invalid_response';
                }
                if ($fileResult['is_infected']) {
                    Log::warning('ClamAV detected malware', [
                        'file' => $fileResult['name'] ?? basename($absolutePath),
                        'viruses' => $fileResult['viruses'] ?? [],
                    ]);

                    return 'infected';
                }
            }

            Log::info('ClamAV scan clean', ['file_size_bytes'=>$fileSize]);
            return 'clean';
        } catch (\Throwable $e) {
            Log::error('ClamAV scan exception', [
                'error' => $e->getMessage(),
                'path' => $absolutePath,
            ]);

            return 'unavailable';
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }
    }
}
