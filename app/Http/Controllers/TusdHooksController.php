<?php

namespace App\Http\Controllers;

use App\Support\ApiTokens;
use App\Support\AuthTokens;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use App\Models\File;
use App\Models\UploadSession;
use App\Utils\FileHelper;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use App\Services\SettingsService;

class TusdHooksController extends Controller
{
    /**
     * Handle incoming tusd hook requests
     * tusd sends different hook types: pre-create, post-create, post-receive, post-finish, post-terminate
     * 
     * Security: This endpoint should only be called by the tusd process.
     * We check the source IP and require the TUSD_HOOK_SECRET key.
     */
    public function handleHook(Request $request)
    {
        // Security: Verify request is from internal network (tusd process)
        $clientIp = $request->ip();
        $allowedNetworks = [
            '172.', // Docker bridge networks
            '10.',  // Private network
            '192.168.', // Private network
            '127.0.0.1', // Localhost IPv4
            '::1', // Localhost IPv6
        ];
        
        $isAllowed = false;
        foreach ($allowedNetworks as $network) {
            if (str_starts_with($clientIp, $network)) {
                $isAllowed = true;
                break;
            }
        }
        
        if (!$isAllowed) {
            Log::warning('tusd hook rejected: unauthorized source IP', [
                'ip' => $clientIp
            ]);
            return response()->json(['ok' => false, 'message' => 'Forbidden'], 403);
        }

        // The IP check alone is not enough, because Docker's port mapping can
        // make outside clients arrive from a 172.x address. Every hook call
        // must also carry TUSD_HOOK_SECRET. The bundled tusd sends it as the
        // password in its hook URL (http://tusd:<key>@127.0.0.1/...), which
        // reaches us as HTTP basic auth. A proxy can send a Hook-Secret header
        // instead. With no key configured, every hook call is refused.
        $hookSecret = (string) config('services.tusd.hook_secret');
        $providedSecret = (string) ($request->getPassword() ?? $request->header('Hook-Secret'));
        if ($hookSecret === '' || !hash_equals($hookSecret, $providedSecret)) {
            Log::warning('tusd hook rejected: missing or invalid hook key');
            return response()->json(['ok' => false, 'message' => 'Forbidden'], 403);
        }

        $payload = $request->all();
        // Hook type is in the payload's Type field, not in headers
        $hookName = $payload['Type'] ?? null;

        Log::debug('tusd hook received', [
            'hook' => $hookName
        ]);

        switch ($hookName) {
            case 'pre-create':
                return $this->preCreate($request, $payload);
            case 'post-create':
                return $this->postCreate($request, $payload);
            case 'post-finish':
                return $this->postFinish($request, $payload);
            case 'post-terminate':
                return $this->postTerminate($request, $payload);
            default:
                // Other hooks (post-receive) - just acknowledge
                return response()->json(['ok' => true]);
        }
    }

    /**
     * Pre-create hook: Validate JWT, check user permissions, and enforce max upload size
     * Note: Upload ID is not available yet at this stage
     */
    protected function preCreate(Request $request, array $payload)
    {
        try {
            // Extract authorization header from the upload request metadata
            $authHeader = $payload['Event']['HTTPRequest']['Header']['Authorization'][0] ?? null;

            if (!$authHeader) {
                Log::warning('tusd pre-create: No authorization header');
                return response()->json([
                    'ok' => false,
                    'message' => 'Unauthorized: No authorization header'
                ], 401);
            }

            // Extract token from "Bearer <token>"
            $token = str_replace('Bearer ', '', $authHeader);

            // Validate the JWT, or the personal API token
            $user = $this->userFromToken($token);

            if (!$user) {
                Log::warning('tusd pre-create: Invalid token');
                return response()->json([
                    'ok' => false,
                    'message' => 'Unauthorized: Invalid token'
                ], 401);
            }

            // An upload must say how big it is up front. With a deferred
            // length tusd reports a size of 0 here, which would get past
            // every size check below.
            if (!empty($payload['Event']['Upload']['SizeIsDeferred'])) {
                Log::warning('tusd pre-create: Deferred upload length refused', [
                    'user_id' => $user->id,
                ]);
                return response()->json([
                    'ok' => false,
                    'message' => 'The upload size must be given when the upload starts'
                ], 400);
            }

            $upload = $payload['Event']['Upload'] ?? [];
            $fileSize = $upload['Size'] ?? 0;

            // With parallel uploads the browser sends a file as several partial
            // uploads, then asks tusd to join them into a final upload. tusd
            // doesn't check who owns the partials, so make sure they are all
            // this user's before letting the final upload go ahead.
            $partialIds = [];
            if (!empty($upload['IsFinal'])) {
                $partialIds = $this->partialUploadIds($upload);
                if (!$this->partialUploadsBelongTo($user->id, $partialIds)) {
                    Log::warning('tusd pre-create: Final upload refers to partial uploads the user does not own', [
                        'user_id' => $user->id,
                        'partial_uploads' => $upload['PartialUploads'] ?? null
                    ]);
                    return response()->json([
                        'ok' => false,
                        'message' => 'Forbidden'
                    ], 403);
                }
            }

            $settingsService = app(SettingsService::class);
            $maxUploadSize = $settingsService->getMaxUploadSize();

            if ($maxUploadSize) {
                // Check individual file size
                if ($fileSize > $maxUploadSize) {
                    $maxSizeFormatted = $this->formatBytes($maxUploadSize);
                    Log::warning('tusd pre-create: File exceeds max upload size', [
                        'user_id' => $user->id,
                        'file_size' => $fileSize,
                        'max_size' => $maxUploadSize
                    ]);
                    return response()->json([
                        'ok' => false,
                        'message' => "File size exceeds maximum allowed size of {$maxSizeFormatted}"
                    ], 413);
                }

                // Check cumulative size of all pending uploads for this user
                // This prevents malicious users from bypassing frontend validation
                // by uploading multiple files that together exceed the limit
                // A final upload's size already includes its partial uploads,
                // so leave those out or the file would count twice.
                $pendingUploadsSize = UploadSession::where('user_id', $user->id)
                    ->whereIn('status', ['pending', 'complete', 'partial'])
                    ->whereNotIn('upload_id', $partialIds)
                    ->sum('filesize');

                $totalSizeAfterUpload = $pendingUploadsSize + $fileSize;

                if ($totalSizeAfterUpload > $maxUploadSize) {
                    $maxSizeFormatted = $this->formatBytes($maxUploadSize);
                    $currentSizeFormatted = $this->formatBytes($pendingUploadsSize);
                    
                    Log::warning('tusd pre-create: Cumulative upload size exceeds max', [
                        'user_id' => $user->id,
                        'file_size' => $fileSize,
                        'pending_size' => $pendingUploadsSize,
                        'total_would_be' => $totalSizeAfterUpload,
                        'max_size' => $maxUploadSize
                    ]);

                    // Clean up all pending uploads for this user since they're trying to exceed the limit
                    $this->cleanupPendingUploads($user->id);

                    return response()->json([
                        'ok' => false,
                        'message' => "Total upload size would exceed maximum allowed size of {$maxSizeFormatted}. Current pending uploads: {$currentSizeFormatted}. All pending uploads have been cancelled."
                    ], 413);
                }
            }

            Log::info('tusd pre-create: Upload authorized', [
                'user_id' => $user->id,
                'file_size' => $fileSize
            ]);

            return response()->json(['ok' => true]);

        } catch (\Exception $e) {
            Log::error('tusd pre-create error', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'ok' => false,
                'message' => 'Unauthorized'
            ], 401);
        }
    }

    /**
     * The user an upload belongs to. The browser sends its session token. A
     * script sends a personal API token, which needs the shares:create scope
     * and goes through the same account checks as on /api/v1.
     */
    private function userFromToken(?string $token): ?\App\Models\User
    {
        if (ApiTokens::looksLikeToken($token)) {
            return ApiTokens::userForUpload($token);
        }

        return AuthTokens::userFromToken($token);
    }

    /**
     * Clean up all pending uploads for a user (used when they exceed the limit)
     */
    private function cleanupPendingUploads(int $userId): void
    {
        $sessions = UploadSession::where('user_id', $userId)
            ->whereIn('status', ['pending', 'complete', 'partial'])
            ->get();

        foreach ($sessions as $session) {
            // Delete the uploaded file from disk
            $uploadPath = storage_path('app/uploads/' . $session->upload_id);
            if (file_exists($uploadPath)) {
                unlink($uploadPath);
            }
            // Also delete the .info file that tusd creates
            $infoPath = $uploadPath . '.info';
            if (file_exists($infoPath)) {
                unlink($infoPath);
            }

            // Delete associated File record if exists
            if ($session->file_id) {
                $file = File::find($session->file_id);
                if ($file) {
                    $file->delete();
                }
            }

            $session->delete();
        }

        Log::info('tusd: Cleaned up pending uploads for user exceeding limit', [
            'user_id' => $userId,
            'sessions_deleted' => $sessions->count()
        ]);
    }

    /**
     * Post-create hook: Create upload session after tusd has assigned an ID
     */
    protected function postCreate(Request $request, array $payload)
    {
        try {
            // Extract authorization header to get user
            $authHeader = $payload['Event']['HTTPRequest']['Header']['Authorization'][0] ?? null;
            $token = str_replace('Bearer ', '', $authHeader);
            $user = $this->userFromToken($token);

            // Get metadata from the upload
            $metadata = $payload['Event']['Upload']['MetaData'] ?? [];
            $filename = $metadata['filename'] ?? 'unknown';
            $filesize = $payload['Event']['Upload']['Size'] ?? 0;
            $filetype = $metadata['filetype'] ?? 'application/octet-stream';
            $uploadId = $payload['Event']['Upload']['ID'] ?? null;
            
            // Security: Validate upload ID is a safe hex string
            if (!$uploadId || !preg_match('/^[a-f0-9]+$/i', $uploadId)) {
                Log::warning('tusd post-create: Invalid upload ID format', [
                    'upload_id' => $uploadId
                ]);
                return response()->json(['ok' => true]);
            }

            // Create an upload session to track this upload
            $session = UploadSession::create([
                'upload_id' => $uploadId,
                'user_id' => $user->id,
                'filename' => $filename,
                'filesize' => $filesize,
                'filetype' => $filetype,
                'total_chunks' => 1, // tusd handles chunking internally
                'chunks_received' => 0,
                // Partial uploads are only kept to check ownership and size
                // until the final upload joins them. They never become files.
                'status' => !empty($payload['Event']['Upload']['IsPartial']) ? 'partial' : 'pending'
            ]);

            Log::info('tusd post-create: Upload session created', [
                'user_id' => $user->id,
                'upload_id' => $uploadId,
                'filename' => $filename
            ]);

            return response()->json(['ok' => true]);

        } catch (\Exception $e) {
            Log::error('tusd post-create error', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json(['ok' => true]); // Don't fail the upload
        }
    }

    /**
     * Post-finish hook: Create File record in database after upload completes
     */
    protected function postFinish(Request $request, array $payload)
    {
        try {
            $uploadId = $payload['Event']['Upload']['ID'] ?? null;
            
            // Security: Validate upload ID is a safe hex string (tusd generates 32-char hex IDs)
            if (!$uploadId || !preg_match('/^[a-f0-9]+$/i', $uploadId)) {
                Log::warning('tusd post-finish: Invalid upload ID format', [
                    'upload_id' => $uploadId
                ]);
                return response()->json(['ok' => true]);
            }

            // A finished partial upload is just one piece of a file. The final
            // upload that joins the pieces gets the File record.
            if (!empty($payload['Event']['Upload']['IsPartial'])) {
                return response()->json(['ok' => true]);
            }

            $metadata = $payload['Event']['Upload']['MetaData'] ?? [];
            $filename = $metadata['filename'] ?? 'unknown';
            $filesize = $payload['Event']['Upload']['Size'] ?? 0;
            $filetype = $metadata['filetype'] ?? 'application/octet-stream';
            $storagePath = $payload['Event']['Upload']['Storage']['Path'] ?? null;
            $isBundle = ($metadata['isBundle'] ?? 'false') === 'true';

            // Find the upload session
            // For very small/fast uploads, post-finish may arrive before post-create completes
            // So we retry a few times with a small delay
            $session = null;
            $maxRetries = 10;
            for ($attempt = 0; $attempt < $maxRetries; $attempt++) {
                $session = UploadSession::where('upload_id', $uploadId)->first();
                if ($session) {
                    break;
                }
                if ($attempt < $maxRetries - 1) {
                    usleep(100000); // 100ms
                }
            }

            if (!$session) {
                Log::warning('tusd post-finish: Upload session not found after retries', [
                    'upload_id' => $uploadId,
                    'attempts' => $maxRetries
                ]);
                return response()->json(['ok' => true]);
            }

            // tusd copies partial uploads into the final upload but leaves the
            // partials on disk, so remove them now the final file exists.
            if (!empty($payload['Event']['Upload']['IsFinal'])) {
                $this->deletePartialUploads($session->user_id, $this->partialUploadIds($payload['Event']['Upload']));
            }

            // Handle bundle uploads differently
            if ($isBundle) {
                return $this->handleBundleUpload($uploadId, $session, $metadata);
            }

            // Sanitize filename for storage
            $sanitizedFilename = FileHelper::sanitizeFilename($filename);

            // Create file record
            $file = File::create([
                'name'          => $sanitizedFilename,
                'original_name' => $filename,
                'type'          => $filetype,
                'size'          => $filesize,
                'temp_path'     => 'uploads/' . $uploadId, // Path relative to storage/app
                'storage_id'    => Str::uuid()->toString(),
            ]);

            // Update session
            $session->status = 'complete';
            $session->chunks_received = 1;
            $session->file_id = $file->id;
            $session->save();

            Log::info('tusd post-finish: File record created', [
                'file_id' => $file->id,
                'upload_id' => $uploadId,
                'filename' => $filename
            ]);

            return response()->json(['ok' => true]);

        } catch (\Exception $e) {
            Log::error('tusd post-finish error', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json(['ok' => true]); // Don't fail the upload
        }
    }

    /**
     * Most files one bundle may hold.
     */
    private const MAX_BUNDLE_FILES = 10000;

    /**
     * The zip entries to unpack: the files the manifest lists that are really
     * in the zip. Null if, unpacked, they would hold more files than
     * MAX_BUNDLE_FILES or be bigger than the upload size limit.
     */
    protected function bundleEntriesToExtract(\ZipArchive $zip, array $manifestFiles): ?array
    {
        if (count($manifestFiles) > self::MAX_BUNDLE_FILES) {
            return null;
        }

        $maxUploadSize = app(SettingsService::class)->getMaxUploadSize();

        $entries = [];
        $total = 0;

        foreach ($manifestFiles as $fileInfo) {
            $safePath = $this->sanitizeBundlePath((string) ($fileInfo['path'] ?? ''));
            if ($safePath === null) {
                continue;
            }

            $stat = $zip->statName($safePath);
            if ($stat === false) {
                continue;
            }

            $total += (int) $stat['size'];
            if ($maxUploadSize && $total > $maxUploadSize) {
                return null;
            }

            $entries[] = $safePath;
        }

        return array_values(array_unique($entries));
    }

    /**
     * Handle a bundle upload - extract the zip and create File records for each file
     */
    protected function handleBundleUpload(string $uploadId, UploadSession $session, array $metadata)
    {
        try {
            $bundlePath = storage_path('app/uploads/' . $uploadId);
            $extractDir = storage_path('app/' . UploadSession::bundleExtractPath($uploadId));

            Log::info('tusd post-finish: Processing bundle upload', [
                'upload_id' => $uploadId,
                'bundle_path' => $bundlePath
            ]);

            // Create extraction directory
            if (!file_exists($extractDir)) {
                mkdir($extractDir, 0755, true);
            }

            // Open and extract the zip
            $zip = new \ZipArchive();
            $result = $zip->open($bundlePath);

            if ($result !== true) {
                Log::error('tusd post-finish: Failed to open bundle zip', [
                    'upload_id' => $uploadId,
                    'error_code' => $result
                ]);
                $session->status = 'failed';
                $session->save();
                return response()->json(['ok' => true]);
            }

            // Read the manifest
            $manifestContent = $zip->getFromName('__erugo_manifest__.json');
            if (!$manifestContent) {
                Log::error('tusd post-finish: Bundle manifest not found', [
                    'upload_id' => $uploadId
                ]);
                $zip->close();
                $session->status = 'failed';
                $session->save();
                return response()->json(['ok' => true]);
            }

            $manifest = json_decode($manifestContent, true);
            if (!$manifest || !isset($manifest['files'])) {
                Log::error('tusd post-finish: Invalid bundle manifest', [
                    'upload_id' => $uploadId
                ]);
                $zip->close();
                $session->status = 'failed';
                $session->save();
                return response()->json(['ok' => true]);
            }

            // Only unpack the files the manifest lists, and check their real
            // sizes first, so a small zip can't unpack into something huge.
            $entries = $this->bundleEntriesToExtract($zip, $manifest['files']);
            if ($entries === null) {
                Log::warning('tusd post-finish: Bundle refused, too large or too many files when unpacked', [
                    'upload_id' => $uploadId
                ]);
                $zip->close();
                $session->status = 'failed';
                $session->save();
                return response()->json(['ok' => true]);
            }

            if (!empty($entries)) {
                $zip->extractTo($extractDir, $entries);
            }
            $zip->close();

            // The sizes checked above come from the zip's own directory, which
            // the uploader wrote. Check what actually landed on disk as well.
            $maxUploadSize = app(SettingsService::class)->getMaxUploadSize();
            if ($maxUploadSize && $this->directorySize($extractDir) > $maxUploadSize) {
                Log::warning('tusd post-finish: Bundle refused, unpacked files exceed the upload size limit', [
                    'upload_id' => $uploadId
                ]);
                \Illuminate\Support\Facades\File::deleteDirectory($extractDir);
                $session->status = 'failed';
                $session->save();
                return response()->json(['ok' => true]);
            }

            // Delete the manifest file from extracted directory
            $manifestPath = $extractDir . '/__erugo_manifest__.json';
            if (file_exists($manifestPath)) {
                unlink($manifestPath);
            }

            // Create File records for each file in the manifest
            $fileIds = [];
            foreach ($manifest['files'] as $fileInfo) {
                $filePath = $fileInfo['path'];
                
                // Sanitize the file path to prevent path traversal attacks
                // Remove ../ sequences and normalize path
                $safePath = $this->sanitizeBundlePath($filePath);
                if ($safePath === null) {
                    Log::warning('tusd post-finish: Skipping file with dangerous path', [
                        'upload_id' => $uploadId,
                        'file_path' => $filePath
                    ]);
                    continue;
                }
                
                $extractedFilePath = $extractDir . '/' . $safePath;
                
                // Verify the resolved path is within the extraction directory
                $resolvedPath = realpath($extractedFilePath);
                $resolvedExtractDir = realpath($extractDir);
                
                if ($resolvedPath === false || $resolvedExtractDir === false ||
                    ($resolvedPath !== $resolvedExtractDir && strpos($resolvedPath, $resolvedExtractDir . DIRECTORY_SEPARATOR) !== 0)) {
                    Log::warning('tusd post-finish: Path traversal attempt in bundle', [
                        'upload_id' => $uploadId,
                        'file_path' => $filePath,
                        'resolved_path' => $resolvedPath
                    ]);
                    continue;
                }

                if (!file_exists($extractedFilePath)) {
                    Log::warning('tusd post-finish: Bundle file not found after extraction', [
                        'upload_id' => $uploadId,
                        'file_path' => $safePath
                    ]);
                    continue;
                }

                $sanitizedFilename = FileHelper::sanitizeFilename($fileInfo['originalName']);

                // Create file record - store relative path for bundle files
                $file = File::create([
                    'name'          => $sanitizedFilename,
                    'original_name' => $fileInfo['originalName'],
                    'type'          => $fileInfo['type'] ?? 'application/octet-stream',
                    // The real size on disk, not the size the manifest claims.
                    'size'          => filesize($extractedFilePath),
                    'temp_path'     => UploadSession::bundleExtractPath($uploadId) . '/' . $safePath,
                    'storage_id'    => Str::uuid()->toString(),
                ]);

                $fileIds[] = $file->id;
            }

            // Update session with bundle info
            // We store the file IDs as JSON in a special way - the first file_id points to a pseudo-record
            // and we store the actual IDs in the session metadata
            $session->status = 'complete';
            $session->chunks_received = 1;
            $session->is_bundle = true;
            $session->bundle_file_ids = json_encode($fileIds);
            $session->save();

            // Delete the original zip file to save space
            if (file_exists($bundlePath)) {
                unlink($bundlePath);
            }
            // Also delete the .info file
            $infoPath = $bundlePath . '.info';
            if (file_exists($infoPath)) {
                unlink($infoPath);
            }

            Log::info('tusd post-finish: Bundle extracted successfully', [
                'upload_id' => $uploadId,
                'file_count' => count($fileIds)
            ]);

            return response()->json(['ok' => true]);

        } catch (\Exception $e) {
            Log::error('tusd post-finish: Bundle extraction error', [
                'upload_id' => $uploadId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            $session->status = 'failed';
            $session->save();

            return response()->json(['ok' => true]);
        }
    }

    /**
     * Post-terminate hook: Clean up when upload is cancelled
     */
    protected function postTerminate(Request $request, array $payload)
    {
        try {
            $uploadId = $payload['Event']['Upload']['ID'] ?? null;
            
            // Security: Validate upload ID is a safe hex string
            if (!$uploadId || !preg_match('/^[a-f0-9]+$/i', $uploadId)) {
                Log::warning('tusd post-terminate: Invalid upload ID format', [
                    'upload_id' => $uploadId
                ]);
                return response()->json(['ok' => true]);
            }

            // Find and delete the upload session
            $session = UploadSession::where('upload_id', $uploadId)->first();

            if ($session) {
                // If a file was created, delete it
                if ($session->file_id) {
                    $file = File::find($session->file_id);
                    if ($file) {
                        $file->delete();
                    }
                }
                $session->delete();

                Log::info('tusd post-terminate: Upload session cleaned up', [
                    'upload_id' => $uploadId
                ]);
            }

            return response()->json(['ok' => true]);

        } catch (\Exception $e) {
            Log::error('tusd post-terminate error', [
                'error' => $e->getMessage()
            ]);

            return response()->json(['ok' => true]);
        }
    }

    /**
     * The IDs of the partial uploads a final upload was joined from.
     */
    private function partialUploadIds(array $upload): array
    {
        $ids = $upload['PartialUploads'] ?? [];
        if (!is_array($ids)) {
            return [];
        }

        return array_values(array_filter($ids, function ($id) {
            return is_string($id) && preg_match('/^[a-f0-9]+$/i', $id);
        }));
    }

    /**
     * Check that every partial upload belongs to the user. The post-create
     * hook that records a partial can arrive late, so wait briefly for it.
     */
    private function partialUploadsBelongTo(int $userId, array $ids): bool
    {
        if (empty($ids)) {
            return false;
        }

        $ids = array_values(array_unique($ids));
        $maxRetries = 10;
        for ($attempt = 0; $attempt < $maxRetries; $attempt++) {
            $owned = UploadSession::whereIn('upload_id', $ids)
                ->where('user_id', $userId)
                ->where('status', 'partial')
                ->count();
            if ($owned === count($ids)) {
                return true;
            }
            if ($attempt < $maxRetries - 1) {
                usleep(100000); // 100ms
            }
        }

        return false;
    }

    /**
     * Delete a user's partial uploads, both the files and their sessions.
     */
    private function deletePartialUploads(int $userId, array $ids): void
    {
        if (empty($ids)) {
            return;
        }

        $sessions = UploadSession::whereIn('upload_id', $ids)
            ->where('user_id', $userId)
            ->where('status', 'partial')
            ->get();

        foreach ($sessions as $session) {
            $uploadPath = storage_path('app/uploads/' . $session->upload_id);
            foreach ([$uploadPath, $uploadPath . '.info'] as $path) {
                if (file_exists($path)) {
                    unlink($path);
                }
            }
            $session->delete();
        }
    }

    /**
     * Sanitize a bundle file path to prevent path traversal attacks
     * Returns null if the path is dangerous and should be skipped
     */
    private function directorySize(string $dir): int
    {
        $total = 0;
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($files as $file) {
            if ($file->isFile() && !$file->isLink()) {
                $total += $file->getSize();
            }
        }

        return $total;
    }

    private function sanitizeBundlePath(string $path): ?string
    {
        // Remove null bytes first. Stripped any later, ".\0." would get past
        // the ".." check below and then turn into "..".
        $path = str_replace("\0", '', $path);

        // Normalize directory separators
        $path = str_replace('\\', '/', $path);
        
        // Check for dangerous patterns before sanitization
        if (strpos($path, '..') !== false) {
            return null;
        }
        
        // Remove leading slashes
        $path = ltrim($path, '/');
        
        // Clean up double slashes
        $path = preg_replace('/\/+/', '/', $path);
        
        // If empty after sanitization, reject
        if (empty($path)) {
            return null;
        }
        
        return $path;
    }

    /**
     * Format bytes into human readable format
     */
    private function formatBytes(int $bytes): string
    {
        if ($bytes >= 1073741824) { // 1 GB
            return round($bytes / 1073741824, 2) . ' GB';
        } elseif ($bytes >= 1048576) { // 1 MB
            return round($bytes / 1048576, 2) . ' MB';
        } elseif ($bytes >= 1024) { // 1 KB
            return round($bytes / 1024, 2) . ' KB';
        }
        return $bytes . ' bytes';
    }
}

