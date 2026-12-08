<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\Share;
use App\Models\File;
use App\Models\UploadSession;
use App\Models\ReverseShareInvite;
use App\Models\Setting;
use App\Jobs\ComputeFileChecksums;
use App\Jobs\RecalculatePhysicalStorage;
use App\Mail\shareCreatedMail;
use App\Jobs\sendEmail;
use App\Utils\PathGuard;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;

class AppUploadsController extends Controller
{
    /**
     * Verify if an upload session exists and is valid for resuming
     * This is used by the app to check if a previous TUS upload can be resumed
     */
    public function verify(Request $request, string $uploadId): JsonResponse
    {
        $user = Auth::user();

        if (!$user) {
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_UNAUTHORIZED',
                'message' => 'Unauthorized'
            ], 401);
        }

        // Check if the upload session exists and belongs to this user
        $session = UploadSession::where('upload_id', $uploadId)
            ->where('user_id', $user->id)
            ->whereIn('status', ['pending', 'complete'])
            ->first();

        if (!$session) {
            return response()->json([
                'status' => 'error',
                'code' => 'UPLOAD_SESSION_NOT_FOUND',
                'message' => 'Upload session not found'
            ], 404);
        }

        // Also verify the file still exists on disk
        $uploadPath = storage_path('app/uploads/' . $uploadId);
        $available = is_file($uploadPath);
            if ($session->is_bundle && $session->status === 'complete') {
                $ids = $session->getBundleFileIdsArray();
                $bundleFiles = File::whereIn('id', $ids)->whereNull('share_id')->get();
                $available = count($ids) > 0 && $bundleFiles->count() === count($ids) && $bundleFiles->every(fn ($file) => $file->temp_path && is_file(storage_path('app/' . $file->temp_path)) && PathGuard::isWithin(storage_path('app/' . $file->temp_path), storage_path('app/uploads')));
            }
            if (!$available) {
              // Do not delete the session from a read-only verification request.
              return response()->json([
                'status' => 'error',
                'code' => 'UPLOAD_FILE_NOT_FOUND',
                'message' => 'Upload file not found'
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Upload session valid',
            'data' => [
                'upload_id' => $uploadId,
                'status' => $session->status,
                'filename' => $session->filename,
                'filesize' => $session->filesize
            ]
        ]);
    }

    /**
     * Create a share from TUS-uploaded files
     * 
     * Request body:
     * - upload_ids: array (required) - Array of TUS upload IDs
     * - name: string (optional) - Share name
     * - description: string (optional) - Share description
     * - expiry_days: integer (optional) - Days until expiry (uses default if not provided)
     * - password: string (optional) - Password to protect the share
     * - download_limit: integer (optional) - Maximum downloads allowed (null = unlimited)
     * - recipients: array (optional) - Array of {name, email} recipients to notify
     * - file_paths: object (optional) - Map of upload_id to relative file path
     */
    public function createShare(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'upload_ids' => ['required', 'array'],
            'upload_ids.*' => ['required', 'string'],
            'name' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'max:500'],
            'expiry_days' => ['nullable', 'integer', 'min:1'],
            'password' => ['nullable', 'string'],
            'download_limit' => ['nullable', 'integer', 'min:1'],
            'recipients' => ['nullable', 'array'],
            'recipients.*.name' => ['required_with:recipients', 'string'],
            'recipients.*.email' => ['required_with:recipients', 'email'],
            'file_paths' => ['nullable', 'array'],
            'reverse_share_invite_id' => ['nullable','integer','min:1'],
            'download_speed_limit_kbps' => ['nullable','integer','min:0','max:1000000'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'code' => 'VALIDATION_ERROR',
                'message' => 'Validation failed',
                'data' => [
                    'errors' => $validator->errors()
                ]
            ], 422);
        }

        // Same rule as the web upload: accounts made through a live share
        // invite can only take part in live shares.
        $user = Auth::user();
        if ($user && $user->isRestricted()) {
            return response()->json([
                'status' => 'error',
                'code' => 'USER_RESTRICTED',
                'message' => 'Restricted users cannot create shares'
            ], 403);
        }

        // Calculate expiry date from expiry_days (or use default)
        $maxExpiryTime = Setting::where('key', 'max_expiry_time')->first()?->value;
        $defaultExpiryTime = Setting::where('key', 'default_expiry_time')->first()?->value ?? 7;
        
        $expiryDays = $request->expiry_days ?? (int) $defaultExpiryTime;
        
        // Validate against max expiry
        if ($maxExpiryTime !== null && $expiryDays > (int) $maxExpiryTime) {
            return response()->json([
                'status' => 'error',
                'code' => 'SHARE_EXPIRY_TOO_LONG',
                'message' => 'Expiry days exceeds maximum allowed',
                'data' => [
                    'max_expiry_days' => (int) $maxExpiryTime
                ]
            ], 400);
        }
        
        $expiryDate = Carbon::now()->addDays($expiryDays);

        $user = Auth::user();

        if (!$user) {
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_UNAUTHORIZED',
                'message' => 'Unauthorized'
            ], 401);
        }

        return app(\App\Services\ReverseShareFinalization::class)->run(
            $request, $user, fn (?ReverseShareInvite $invite) => $this->buildShare($request, $user, $expiryDate, $invite), true
        );
    }

    /**
     * Move completed uploads into a new share. $invite is the guest's reverse
     * share invite, and null for a signed-in user.
     */
    private function buildShare(Request $request, $user, Carbon $expiryDate, ?ReverseShareInvite $invite): JsonResponse
    {
        // Generate a unique long ID for the share
        $longId = app('App\Http\Controllers\SharesController')->generateLongId();

        // Create the share destination directory
        $sharePath = $user->id . '/' . $longId;
        $completePath = storage_path('app/shares/' . $sharePath);

    
        // Find files from upload sessions by TUS upload IDs
        // Use retry loop to handle race condition where post-finish hooks
        // may still be processing when this endpoint is called
        $expectedCount = count($request->upload_ids);
        $maxRetries = 5;
        $sessions = null;

        for ($attempt = 0; $attempt < $maxRetries; $attempt++) {
            $sessions = UploadSession::whereIn('upload_id', $request->upload_ids)
                ->where('user_id', $user->id)
                ->where('status', 'complete')
                ->get();

            if ($sessions->count() === $expectedCount) {
                break;
            }

            if ($attempt < $maxRetries - 1) {
                $delayMs = 100 * pow(2, $attempt);
                usleep($delayMs * 1000);

                Log::debug('Waiting for upload sessions to complete', [
                    'attempt' => $attempt + 1,
                    'found' => $sessions->count(),
                    'expected' => $expectedCount,
                    'delay_ms' => $delayMs
                ]);
            }
        }

        if ($sessions->count() !== $expectedCount) {
            Log::warning('Upload sessions not complete after retries', [
                'found' => $sessions->count(),
                'expected' => $expectedCount,
                'upload_ids' => $request->upload_ids
            ]);

            return response()->json([
                'status' => 'error',
                'code' => 'UPLOADS_NOT_COMPLETE',
                'message' => 'Some uploads were not found or not completed'
            ], 400);
        }

        // Get file records from sessions
        // Handle both regular uploads and bundle uploads
        $fileIds = [];
        $isBundleUpload = false;

        foreach ($sessions as $session) {
            if ($session->is_bundle && $session->bundle_file_ids) {
                $bundleFileIds = $session->getBundleFileIdsArray();
                $fileIds = array_merge($fileIds, $bundleFileIds);
                $isBundleUpload = true;
            } elseif ($session->file_id) {
                $fileIds[] = $session->file_id;
            }
        }

        $fileIds = array_filter($fileIds);
        $files = File::whereIn('id', $fileIds)->get();

        if ($files->count() === 0) {
            return response()->json([
                'status' => 'error',
                'code' => 'NO_FILES_FOUND',
                'message' => 'No files found for the uploads'
            ], 400);
        }

        if ($rejection = app(\App\Services\UploadAntivirus::class)->rejectIfUnsafe($files, $sessions)) {
            return $rejection;
        }

        Log::info('AppUploadsController::createShare: Processing files', [
            'file_count' => $files->count(),
            'is_bundle' => $isBundleUpload
        ]);

        // Calculate total size of all files
        $totalSize = 0;
        $fileCount = $files->count();
        foreach ($files as $file) {
            $totalSize += $file->size;
        }

        $attributes = [
            'name' => $request->name,
            'description' => $request->description,
            'expires_at' => $expiryDate,
            'user_id' => $user->id,
            'path' => $sharePath,
            'long_id' => $longId,
            'size' => $totalSize,
            'file_count' => $fileCount,
            'status' => 'ready',
            'password' => $request->password ? Hash::make($request->password) : null,
            'download_limit' => $request->download_limit,
            'download_speed_limit_kbps' => $invite ? null : ($request->integer('download_speed_limit_kbps') ?: null),
        ];
        $filePaths = $request->file_paths ?? [];
            $map = [];
            foreach ($sessions as $session) if (!$session->is_bundle && $session->file_id) $map[$session->file_id] = $session->upload_id;
            $folder = function (File $file) use ($filePaths, $map) {
                if (str_contains($file->temp_path, '_extracted/')) {
                    $parts = explode('_extracted/', $file->temp_path, 2);
                    $path = implode('/', array_slice(explode('/', $parts[1]), 0, -1));
                } else {
                    $path = implode('/', array_slice(explode('/', $filePaths[$map[$file->id] ?? ''] ?? ''), 0, -1));
                }
                return $this->sanitizePath($path);
            };
        try {
            $share = app(\App\Services\NewSharePublication::class)->publish($attributes, $user, $invite, $files, $sessions, $folder);
        } catch (\Throwable $e) {
            Log::error('Share publication failed', ['error' => $e->getMessage()]);
            return response()->json(['status'=>'error','code'=>'SHARE_PUBLICATION_FAILED','message'=>'Share could not be finalized. Temporary uploads have been retained.'], 500);
        }

        // Work out the files' CRC32s in the background, so a zip of them
        // can resume if the download breaks.
        try { ComputeFileChecksums::dispatch($share->id); RecalculatePhysicalStorage::dispatch(); } catch (\Throwable $e) { Log::error('Share post-publication job failed', ['error'=>$e->getMessage()]); }

        // Handle guest user flow
        if ($user->is_guest && $invite) {

            if ($invite->user) {
                $this->sendShareCreatedEmail($share, $invite->user);
            } else {
                Log::error('Guest user has no invite user', ['user_id' => $user->id]);
            }

      
            // Log the user out and delete the guest user
            Auth::logout();
            $user->delete();

            return response()->json([
                'status' => 'success',
                'message' => 'Share created',
                'data' => [
                    'share_created' => true,
                    'guest_session_ended' => true
                ]
            ]);
        }

        // Invite was resolved and locked before any files were moved.
        $activeInvite = $invite;

        if ($activeInvite) {

            if ($activeInvite->user) {
                $this->sendShareCreatedEmail($share, [
                    'name' => $activeInvite->user->name,
                    'email' => $activeInvite->user->email
                ]);
            }


            return response()->json([
                'status' => 'success',
                'message' => 'Share created',
                'data' => [
                    'share' => $this->formatShare($share)
                ]
            ]);
        }

        // Process recipients if provided (normal share flow)
        if ($request->has('recipients') && is_array($request->recipients)) {
            foreach ($request->recipients as $recipient) {
                if (is_array($recipient) && isset($recipient['name']) && isset($recipient['email'])) {
                    $this->sendShareCreatedEmail($share, $recipient);
                }
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Share created',
            'data' => [
                'share' => $this->formatShare($share)
            ]
        ]);
    }

    /**
     * Send email notification that a share has been created
     */
    private function sendShareCreatedEmail(Share $share, $recipient): void
    {
        $user = Auth::user();
        if ($recipient) {
            // Handle both array and object recipients
            $email = is_array($recipient) ? $recipient['email'] : $recipient->email;
            try { sendEmail::dispatch($email, shareCreatedMail::class, [
                'user' => $user,
                'share' => $share,
                'recipient' => $recipient
            ]); } catch (\Throwable $e) { Log::error('Share created, but notification could not be queued', ['share_id'=>$share->id,'error'=>$e->getMessage()]); }
        }
    }

    /**
     * Format share for response
     */
    private function formatShare(Share $share): array
    {
        return [
            'id' => $share->id,
            'long_id' => $share->long_id,
            'name' => $share->name,
            'description' => $share->description,
            'expires_at' => $share->expires_at,
            'download_limit' => $share->download_limit,
            'download_count' => $share->download_count,
            'size' => $share->size,
            'file_count' => $share->file_count,
            'status' => $share->status,
            'public' => (bool) $share->public,
            'path' => $share->path,
            'created_at' => $share->created_at,
            'updated_at' => $share->updated_at,
            'password_protected' => $share->password ? true : false,
        ];
    }

    /**
     * Sanitize a file path to prevent directory traversal attacks
     * Removes ../, ..\, and leading slashes
     */
    private function sanitizePath(string $path): string
    {
        // Normalize directory separators
        $path = str_replace('\\', '/', $path);
        
        // Remove any ../ or ..\ sequences
        $path = preg_replace('/\.\.[\\/\\\\]/', '', $path);
        
        // Also remove standalone ..
        $path = preg_replace('/\.\./', '', $path);
        
        // Remove leading slashes to prevent absolute paths
        $path = ltrim($path, '/');
        
        // Remove any null bytes
        $path = str_replace("\0", '', $path);
        
        // Clean up any double slashes that may have resulted
        $path = preg_replace('/\/+/', '/', $path);
        
        return $path;
    }

    /**
     * Recursively delete a directory and its contents
     */
    private function recursiveDelete(string $dir): bool
    {
        if (!is_dir($dir)) {
            return false;
        }

        $items = scandir($dir);
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                $this->recursiveDelete($path);
            } else {
                unlink($path);
            }
        }

        return rmdir($dir);
    }
}
