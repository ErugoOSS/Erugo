<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Auth;

use App\Models\Share;
use App\Models\File;
use App\Models\UploadSession;
use App\Models\ReverseShareInvite;
use Carbon\Carbon;
use App\Jobs\ComputeFileChecksums;
use App\Jobs\RecalculatePhysicalStorage;
use App\Utils\PathGuard;
use App\Mail\shareCreatedMail;
use App\Jobs\sendEmail;
use App\Models\Setting;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

class UploadsController extends Controller
{
  /**
   * Verify if an upload session exists and is valid for resuming
   * This is used by the frontend to check if a previous tus upload can be resumed
   */
  public function verifyUpload(Request $request, string $uploadId)
  {
    $user = Auth::user();
    if (!$user) {
      return response()->json([
        'status' => 'error',
        'message' => 'Unauthorized'
      ], 401);
    }

    // Check if the upload session exists and belongs to this user.
    // Parallel uploads are resumed from their partial uploads.
    $session = UploadSession::where('upload_id', $uploadId)
      ->where('user_id', $user->id)
      ->whereIn('status', ['pending', 'complete', 'partial'])
      ->first();

    if (!$session) {
      return response()->json([
        'status' => 'error',
        'message' => 'Upload session not found'
      ], 404);
    }

    // Also verify the file still exists on disk
    $uploadPath = storage_path('app/uploads/' . $uploadId);
    if (!file_exists($uploadPath)) {
      // Clean up the orphaned session
      $session->delete();
      return response()->json([
        'status' => 'error',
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
   * Create a share from tusd-uploaded files
   */
  public function createShareFromUploads(Request $request)
  {
    $validator = Validator::make($request->all(), [
      'upload_id' => ['required', 'string'],
      'name' => ['string', 'max:255'],
      'description' => ['max:500'],
      'uploadIds' => ['required', 'array'],
      'uploadIds.*' => ['required', 'string'],
      'expiry_date' => ['required', 'date']
    ]);

    if ($validator->fails()) {
      return response()->json([
        'status' => 'error',
        'message' => 'Validation failed',
        'data' => [
          'errors' => $validator->errors()
        ]
      ], 422);
    }

    $maxExpiryTime = Setting::where('key', 'max_expiry_time')->first()->value;
    $expiryDate = Carbon::parse($request->expiry_date);

    if ($maxExpiryTime !== null) {
      $now = Carbon::now();

      if ($now->diffInDays($expiryDate) > $maxExpiryTime) {
        return response()->json([
          'status' => 'error',
          'message' => 'Expiry date is too long',
          'data' => [
            'max_expiry_time' => $maxExpiryTime
          ]
        ], 400);
      }
    }

    $user = Auth::user();
    if (!$user) {
      return response()->json([
        'status' => 'error',
        'message' => 'Unauthorized'
      ], 401);
    }

    if ($user->isRestricted()) {
      return response()->json([
        'status' => 'error',
        'message' => 'Restricted users cannot create shares'
      ], 403);
    }

    if (!$user->is_guest) {
      return $this->buildShareFromUploads($request, $user, $expiryDate, null);
    }

    return ReverseShareInvite::buildGuestShare(
      $user,
      fn (ReverseShareInvite $invite) => $this->buildShareFromUploads($request, $user, $expiryDate, $invite)
    ) ?? response()->json([
      'status' => 'error',
      'message' => 'A share has already been created from this invite'
    ], 409);
  }

  /**
   * Move completed uploads into a new share. $invite is the guest's reverse
   * share invite, and null for a signed-in user.
   */
  private function buildShareFromUploads(Request $request, $user, Carbon $expiryDate, ?ReverseShareInvite $invite)
  {
    // Generate a unique long ID for the share
    $longId = app('App\Http\Controllers\SharesController')->generateLongId();

    // Create the share destination directory
    $sharePath = $user->id . '/' . $longId;
    $completePath = storage_path('app/shares/' .  $sharePath);

    if (!file_exists($completePath)) {
      mkdir($completePath, 0750, true);
    }

    // Find files from upload sessions by tusd upload IDs
    // Use retry loop to handle race condition where post-finish hooks
    // may still be processing when this endpoint is called (especially with many small files)
    $expectedCount = count($request->uploadIds);
    $maxRetries = 5;
    $sessions = null;

    for ($attempt = 0; $attempt < $maxRetries; $attempt++) {
      $sessions = UploadSession::whereIn('upload_id', $request->uploadIds)
        ->where('user_id', $user->id)
        ->where('status', 'complete')
        ->get();

      if ($sessions->count() === $expectedCount) {
        // All sessions found and complete
        break;
      }

      if ($attempt < $maxRetries - 1) {
        // Wait with exponential backoff: 100ms, 200ms, 400ms, 800ms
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
        'upload_ids' => $request->uploadIds
      ]);

      return response()->json([
        'status' => 'error',
        'message' => 'Some uploads were not found or not completed'
      ], 400);
    }

    // Get file records from sessions
    // Handle both regular uploads and bundle uploads
    $fileIds = [];
    $isBundleUpload = false;

    foreach ($sessions as $session) {
      if ($session->is_bundle && $session->bundle_file_ids) {
        // Bundle upload - get all file IDs from the bundle
        $bundleFileIds = $session->getBundleFileIdsArray();
        $fileIds = array_merge($fileIds, $bundleFileIds);
        $isBundleUpload = true;
      } elseif ($session->file_id) {
        // Regular upload
        $fileIds[] = $session->file_id;
      }
    }

    $fileIds = array_filter($fileIds);
    $files = $this->dropMacMetadata(File::whereIn('id', $fileIds)->get());

    if ($files->count() === 0) {
      return response()->json([
        'status' => 'error',
        'message' => 'No files found for the uploads'
      ], 400);
    }

    Log::info('createShareFromUploads: Processing files', [
      'file_count' => $files->count(),
      'is_bundle' => $isBundleUpload
    ]);

    // Calculate total size of all files
    $totalSize = 0;
    $fileCount = $files->count();
    foreach ($files as $file) {
      $totalSize += $file->size;
    }

    $password = $request->password;
    $passwordConfirm = $request->password_confirm;

    if ($password) {
      if ($password !== $passwordConfirm) {
        return response()->json([
          'status' => 'error',
          'message' => 'Password confirmation does not match'
        ], 400);
      }
    }

    // Create the share record
    $share = Share::create([
      'name' => $request->name,
      'description' => $request->description,
      'expires_at' => $expiryDate,
      'user_id' => $user->id,
      'path' => $sharePath,
      'long_id' => $longId,
      'size' => $totalSize,
      'file_count' => $fileCount,
      // Nothing is zipped ahead of time, so the share can be downloaded as
      // soon as its files are in place.
      'status' => 'ready',
      'password' => $password ? Hash::make($password) : null
    ]);

    // Create a mapping from upload_id to file for path lookup (for non-bundle uploads)
    $uploadIdToFile = [];
    foreach ($sessions as $session) {
      if (!$session->is_bundle && $session->file_id) {
        $uploadIdToFile[$session->upload_id] = $files->firstWhere('id', $session->file_id);
      }
    }

    // Associate files with the share and move from tusd uploads to share directory
    foreach ($files as $file) {
      // Move file from tusd uploads to share directory
      $sourcePath = storage_path('app/' . $file->temp_path);
      
      // Determine the original path based on whether this is a bundle file or not
      if ($isBundleUpload) {
        // For bundle files, the path is embedded in temp_path after '_extracted/'
        // e.g., 'uploads/abc123_extracted/folder/file.txt' -> 'folder/file.txt'
        $tempPathParts = explode('_extracted/', $file->temp_path);
        if (count($tempPathParts) > 1) {
          $bundleFilePath = $tempPathParts[1];
          $pathParts = explode('/', $bundleFilePath);
          array_pop($pathParts); // Remove filename
          $originalPath = implode('/', $pathParts);
        } else {
          $originalPath = '';
        }
      } else {
        // For regular uploads, use the filePaths from the request
        $uploadId = null;
        foreach ($uploadIdToFile as $uid => $f) {
          if ($f && $f->id === $file->id) {
            $uploadId = $uid;
            break;
          }
        }
        
        $originalPath = $request->filePaths[$uploadId] ?? '';
        $originalPath = explode('/', $originalPath);
        $originalPath = implode('/', array_slice($originalPath, 0, -1));
        
        // Sanitize path to prevent directory traversal attacks
        $originalPath = $this->sanitizePath($originalPath);
      }

      $destPath = $completePath . '/' . $originalPath;
      
      // Verify the resolved path is within the share directory
      // Create parent directories first so realpath can resolve
      if (!file_exists($destPath)) {
        mkdir($destPath, 0750, true);
      }
      $resolvedPath = realpath($destPath);
      $resolvedSharePath = realpath($completePath);
      
      if ($resolvedPath === false || $resolvedSharePath === false ||
          ($resolvedPath !== $resolvedSharePath && strpos($resolvedPath, $resolvedSharePath . DIRECTORY_SEPARATOR) !== 0)) {
        Log::warning('Path traversal attempt detected', [
          'user_id' => $user->id,
          'original_path' => $request->filePaths[$uploadId] ?? '',
          'resolved_path' => $resolvedPath,
          'share_path' => $resolvedSharePath
        ]);
        
        // Clean up and skip this file
        continue;
      }
      
      // Use sanitized filename from database for file operations. Two uploads
      // can end up with the same name after sanitising (e.g. "a?.txt" and
      // "a_.txt"), so give the later one a free name instead of overwriting.
      $sanitizedFilename = $this->freeFilename($destPath, $file->name);
      $file->name = $sanitizedFilename;
      $destFile = $destPath . '/' . $sanitizedFilename;
      
      // Move file to share directory
      // rename() is instant on same filesystem (common case in containers);
      // falls back to copy+unlink on EXDEV (cross-filesystem volume mounts).
      if (file_exists($sourcePath)) {
        if (!rename($sourcePath, $destFile)) {
          if (copy($sourcePath, $destFile)) {
            unlink($sourcePath);
          }
        }
      }
      
      // Clean up tusd .info file (only for non-bundle files)
      if (!$isBundleUpload) {
        $infoPath = $sourcePath . '.info';
        if (file_exists($infoPath)) {
          unlink($infoPath);
        }
      }

      // Update file record
      $file->share_id = $share->id;
      $file->full_path = $originalPath;
      $file->temp_path = null;
      $file->save();
    }

    // Clean up upload sessions and bundle extraction directories
    foreach ($sessions as $session) {
      if ($session->is_bundle) {
        // Clean up the extraction directory
        $extractDir = storage_path('app/uploads/' . $session->upload_id . '_extracted');
        if (is_dir($extractDir)) {
          $this->recursiveDelete($extractDir);
        }
      }
      $session->delete();
    }

    // Work out the files' CRC32s in the background, so a zip of them can
    // resume if the download breaks.
    ComputeFileChecksums::dispatch($share->id);
    RecalculatePhysicalStorage::dispatch();

    if ($invite) {
      // Guest user flow
      $share->public = false;
      $share->invite_id = $invite->id;
      $share->user_id = null;
      $share->save();

      if ($invite->user) {
        $this->sendShareCreatedEmail($share, $invite->user);
      } else {
        Log::error('Guest user has no invite user', ['user_id' => $user->id]);
      }

      $invite->finishGuestUpload();

      //log the user out
      Auth::logout();
      $user->delete();

      $cookie = cookie('refresh_token', '', 0, null, null, $request->isSecure(), true);
      return response()->json([
        'status' => 'success',
        'message' => 'Share created',
      ])->withCookie($cookie);
    }

    // Check if this existing user has an active reverse share invite
    // (i.e., they accepted an invite by logging in and are now uploading)
    $activeInvite = ReverseShareInvite::where('guest_user_id', $user->id)
      ->where('recipient_email', $user->email)
      ->whereNotNull('used_at')
      ->whereNull('completed_at')
      ->first();

    if ($activeInvite) {
      // Existing user uploading via reverse share invite
      // Keep the share associated with their account but also notify the requester
      $share->invite_id = $activeInvite->id;
      $share->save();

      // Send notification to the requester
      if ($activeInvite->user) {
        $this->sendShareCreatedEmail($share, [
          'name' => $activeInvite->user->name,
          'email' => $activeInvite->user->email
        ]);
      }

      // Mark the invite as completed
      $activeInvite->completed_at = now();
      $activeInvite->guest_user_id = null; // Clear the link since upload is done
      $activeInvite->save();

      return response()->json([
        'status' => 'success',
        'message' => 'Share created',
        'data' => [
          'share' => $share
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
        'share' => $share
      ]
    ]);
  }

  /**
   * Add files to an existing multi-file share.
   * Moves uploaded files into the share directory and updates the DB.
   */
  public function addFilesToShare(Request $request, $shareId)
  {
    $user = Auth::user();
    if (!$user) {
      return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 401);
    }

    $share = Share::find($shareId);
    if (!$share) {
      return response()->json(['status' => 'error', 'message' => 'Share not found'], 404);
    }

    if ($user->id !== $share->user_id && !$user->admin) {
      return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 401);
    }

    if ($share->isGone()) {
      return response()->json(['status' => 'error', 'message' => 'Share has been deleted'], 422);
    }

    $validator = Validator::make($request->all(), [
      'uploadIds'    => ['required', 'array', 'min:1'],
      'uploadIds.*'  => ['required', 'string'],
    ]);
    if ($validator->fails()) {
      return response()->json(['status' => 'error', 'message' => 'Validation failed', 'data' => ['errors' => $validator->errors()]], 422);
    }

    $sessions = $this->waitForSessions($request->uploadIds, $user->id);
    if (!$sessions) {
      return response()->json(['status' => 'error', 'message' => 'Some uploads were not found or not completed'], 400);
    }

    [$files, $isBundleUpload] = $this->filesFromSessions($sessions);
    $files = $this->dropMacMetadata($files);
    if ($files->count() === 0) {
      return response()->json(['status' => 'error', 'message' => 'No files found for the uploads'], 400);
    }

    // A share from before zips were written on download may still be packed
    // in one. Its files have to be loose before more can be added.
    if (!$share->unpackZip()) {
      return response()->json(['status' => 'error', 'message' => 'This share\'s files could not be unpacked'], 409);
    }

    $completePath = storage_path('app/shares/' . $share->path);
    if (!is_dir($completePath)) {
      mkdir($completePath, 0750, true);
    }

    $uploadIdToFile = $this->buildUploadIdToFileMap($sessions, $files);
    $addedNow = [];

    foreach ($files as $file) {
      $originalPath = $this->resolveOriginalPath($file, $isBundleUpload, $sessions, $uploadIdToFile, $request->filePaths ?? []);
      $originalPath = $this->sanitizePath($originalPath);

      $destPath = rtrim($completePath . '/' . $originalPath, '/');
      if (!is_dir($destPath)) mkdir($destPath, 0750, true);

      if (!PathGuard::isWithin($destPath, $completePath)) {
        Log::warning('Path traversal attempt in addFilesToShare', ['user_id' => $user->id, 'path' => $originalPath]);
        continue;
      }

      $sourcePath = storage_path('app/' . $file->temp_path);

      // Two files of this batch that end up with the same name (after
      // sanitising) must not replace each other; the later one gets a free name.
      if (isset($addedNow[$destPath . '/' . $file->name])) {
        $file->name = $this->freeFilename($destPath, $file->name);
      }
      $destFile = $destPath . '/' . $file->name;
      $addedNow[$destFile] = true;

      // A file with the same name and folder replaces the old one. Remove the
      // old directory entry first: if a clone hard-links it, writing through
      // it (copy() below truncates) would change the clone's file too.
      if (file_exists($destFile) || is_link($destFile)) {
        unlink($destFile);
        $share->files()
          ->where('name', $file->name)
          ->where(function ($q) use ($originalPath) {
            $originalPath ? $q->where('full_path', $originalPath) : $q->whereNull('full_path')->orWhere('full_path', '');
          })
          ->where('id', '!=', $file->id)
          ->delete();
      }

      if (file_exists($sourcePath)) {
        if (!rename($sourcePath, $destFile)) {
          if (copy($sourcePath, $destFile)) unlink($sourcePath);
        }
      }
      if (!$isBundleUpload) {
        $infoPath = $sourcePath . '.info';
        if (file_exists($infoPath)) unlink($infoPath);
      }

      $file->share_id  = $share->id;
      $file->full_path = $originalPath ?: null;
      $file->temp_path = null;
      $file->save();
    }

    foreach ($sessions as $session) {
      if ($session->is_bundle) {
        $extractDir = storage_path('app/uploads/' . $session->upload_id . '_extracted');
        if (is_dir($extractDir)) $this->recursiveDelete($extractDir);
      }
      $session->delete();
    }

    $share->size       = $share->files()->sum('size');
    $share->file_count = $share->files()->count();
    $share->status     = 'ready';
    $share->save();

    ComputeFileChecksums::dispatch($share->id);
    RecalculatePhysicalStorage::dispatch();

    return response()->json(['status' => 'success', 'message' => 'Files added to share', 'data' => ['share' => $share]]);
  }

  /**
   * Replace the single file in a single-file share.
   */
  public function replaceShareFile(Request $request, $shareId)
  {
    $user = Auth::user();
    if (!$user) {
      return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 401);
    }

    $share = Share::find($shareId);
    if (!$share) {
      return response()->json(['status' => 'error', 'message' => 'Share not found'], 404);
    }

    if ($user->id !== $share->user_id && !$user->admin) {
      return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 401);
    }

    if ($share->isGone()) {
      return response()->json(['status' => 'error', 'message' => 'Share has been deleted'], 422);
    }

    // The admin setting only hid the button before. Enforce it here too, since
    // it exists for instances where shared files must not change.
    $allowReplacement = (new \App\Services\SettingsService())->get('allow_file_replacement');
    if (in_array($allowReplacement, [false, 0, '0', 'false'], true)) {
      return response()->json(['status' => 'error', 'message' => 'Replacing files is turned off'], 403);
    }

    if ($share->files()->count() !== 1) {
      return response()->json(['status' => 'error', 'message' => 'replaceShareFile requires exactly one file in the share'], 422);
    }

    $validator = Validator::make($request->all(), [
      'uploadIds'   => ['required', 'array', 'min:1', 'max:1'],
      'uploadIds.*' => ['required', 'string'],
    ]);
    if ($validator->fails()) {
      return response()->json(['status' => 'error', 'message' => 'Validation failed', 'data' => ['errors' => $validator->errors()]], 422);
    }

    $sessions = $this->waitForSessions($request->uploadIds, $user->id);
    if (!$sessions) {
      return response()->json(['status' => 'error', 'message' => 'Upload was not found or not completed'], 400);
    }

    $session = $sessions->first();
    $newFile = File::find($session->file_id);
    if (!$newFile) {
      return response()->json(['status' => 'error', 'message' => 'No file record found for upload'], 400);
    }

    // Remove the old file's directory entry. If a clone hard-links it, the
    // clone keeps its own link and its data.
    $oldFile      = $share->files()->first();
    $shareDirPath = storage_path('app/shares/' . $share->path);
    $oldFileFull  = PathGuard::singleShareFile($shareDirPath, $oldFile->full_path, $oldFile->name);
    if ($oldFileFull) unlink($oldFileFull);
    $oldFile->delete();

    // Move new file into share directory root. Unlink anything already at
    // that name first, for the same hard-link reason.
    if (!is_dir($shareDirPath)) mkdir($shareDirPath, 0750, true);
    $sourcePath = storage_path('app/' . $newFile->temp_path);
    $destFile   = $shareDirPath . '/' . $newFile->name;
    if (file_exists($destFile) || is_link($destFile)) unlink($destFile);
    if (file_exists($sourcePath)) {
      if (!rename($sourcePath, $destFile)) {
        if (copy($sourcePath, $destFile)) unlink($sourcePath);
      }
    }
    $infoPath = $sourcePath . '.info';
    if (file_exists($infoPath)) unlink($infoPath);

    $newFile->share_id  = $share->id;
    $newFile->full_path = null;
    $newFile->temp_path = null;
    $newFile->save();

    $session->delete();

    $share->size       = $newFile->size;
    $share->file_count = 1;
    $share->status     = 'ready';
    if ($request->has('name') && filled($request->input('name'))) {
      $share->name = $request->input('name');
    }
    $share->save();

    RecalculatePhysicalStorage::dispatch();

    return response()->json(['status' => 'success', 'message' => 'File replaced', 'data' => ['share' => $share->fresh(['files'])]]);
  }

  // ──────────────────────────────────────────────────────────────────────────
  // Private helpers shared by addFilesToShare / replaceShareFile
  // ──────────────────────────────────────────────────────────────────────────

  /** Wait (with backoff) until all upload sessions are complete. Returns null on timeout. */
  private function waitForSessions(array $uploadIds, int $userId): ?\Illuminate\Support\Collection
  {
    $expected   = count($uploadIds);
    $maxRetries = 5;

    for ($attempt = 0; $attempt < $maxRetries; $attempt++) {
      $sessions = UploadSession::whereIn('upload_id', $uploadIds)
        ->where('user_id', $userId)
        ->where('status', 'complete')
        ->get();

      if ($sessions->count() === $expected) return $sessions;

      if ($attempt < $maxRetries - 1) {
        usleep(100 * (int) pow(2, $attempt) * 1000); // 100ms, 200ms, 400ms, 800ms
      }
    }

    return null;
  }

  /**
   * Remove macOS metadata from a set of uploaded files. Folder uploads from a
   * Mac can include AppleDouble files ("._name") and .DS_Store. Sanitising
   * strips the leading "._", so "._icon.svg" turned into "icon.svg" and could
   * overwrite the real file with 4 KB of resource-fork data (#238).
   */
  private function dropMacMetadata(\Illuminate\Support\Collection $files): \Illuminate\Support\Collection
  {
    return $files->reject(function (File $file) {
      $name = basename(str_replace('\\', '/', (string) ($file->original_name ?: $file->name)));
      if (!str_starts_with($name, '._') && $name !== '.DS_Store') {
        return false;
      }
      if ($file->temp_path) {
        $tempFile = storage_path('app/' . $file->temp_path);
        foreach ([$tempFile, $tempFile . '.info'] as $path) {
          if (is_file($path)) unlink($path);
        }
      }
      $file->delete();
      return true;
    })->values();
  }

  /**
   * $name if nothing exists at $dir/$name yet, otherwise "name-1.ext",
   * "name-2.ext", … Sanitised names can already be 255 bytes long (the usual
   * filesystem limit, and a common reason for two names to collide), so the
   * base is shortened to keep the suffixed name within it.
   */
  private function freeFilename(string $dir, string $name): string
  {
    if (!file_exists($dir . '/' . $name) && !is_link($dir . '/' . $name)) {
      return $name;
    }
    $ext  = pathinfo($name, PATHINFO_EXTENSION);
    $base = $ext === '' ? $name : substr($name, 0, -strlen($ext) - 1);
    for ($i = 1; ; $i++) {
      $suffix    = '-' . $i . ($ext === '' ? '' : '.' . $ext);
      $candidate = substr($base, 0, max(1, 255 - strlen($suffix))) . $suffix;
      if (!file_exists($dir . '/' . $candidate) && !is_link($dir . '/' . $candidate)) {
        return $candidate;
      }
    }
  }

  /** Extract File models from sessions; detect bundle uploads. */
  private function filesFromSessions(\Illuminate\Support\Collection $sessions): array
  {
    $fileIds        = [];
    $isBundleUpload = false;

    foreach ($sessions as $session) {
      if ($session->is_bundle && $session->bundle_file_ids) {
        $fileIds       = array_merge($fileIds, $session->getBundleFileIdsArray());
        $isBundleUpload = true;
      } elseif ($session->file_id) {
        $fileIds[] = $session->file_id;
      }
    }

    $fileIds = array_filter($fileIds);
    return [File::whereIn('id', $fileIds)->get(), $isBundleUpload];
  }

  /** Map upload_id → File for non-bundle sessions. */
  private function buildUploadIdToFileMap(\Illuminate\Support\Collection $sessions, \Illuminate\Support\Collection $files): array
  {
    $map = [];
    foreach ($sessions as $session) {
      if (!$session->is_bundle && $session->file_id) {
        $map[$session->upload_id] = $files->firstWhere('id', $session->file_id);
      }
    }
    return $map;
  }

  /** Determine the subdirectory (within the share dir) for a file. */
  private function resolveOriginalPath(
    File $file,
    bool $isBundleUpload,
    \Illuminate\Support\Collection $sessions,
    array $uploadIdToFile,
    array $filePaths
  ): string {
    if ($isBundleUpload) {
      $parts = explode('_extracted/', $file->temp_path);
      if (count($parts) > 1) {
        $pathParts = explode('/', $parts[1]);
        array_pop($pathParts);
        return implode('/', $pathParts);
      }
      return '';
    }

    $uploadId = null;
    foreach ($uploadIdToFile as $uid => $f) {
      if ($f && $f->id === $file->id) { $uploadId = $uid; break; }
    }

    $path = $filePaths[$uploadId] ?? '';
    $path = implode('/', array_slice(explode('/', $path), 0, -1));
    return $path;
  }

  /**
   * Send email notification that a share has been created
   */
  private function sendShareCreatedEmail(Share $share, $recipient)
  {
    $user = Auth::user();
    if ($recipient) {
      sendEmail::dispatch($recipient['email'], shareCreatedMail::class, [
        'user' => $user,
        'share' => $share,
        'recipient' => $recipient
      ]);
    }
  }

  /**
   * Sanitize a file path to prevent directory traversal attacks
   * Removes ../, ..\, and leading slashes
   */
  private function sanitizePath(string $path): string
  {
    // Normalize directory separators
    $path = str_replace('\\', '/', $path);
    
    // Remove any ../ or ..\ sequences (handles encoded variants too)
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
