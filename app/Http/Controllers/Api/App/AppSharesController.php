<?php

namespace App\Http\Controllers\Api\App;

use App\Support\SharePasswords;
use App\Http\Controllers\Concerns\SendsShareFiles;
use App\Http\Controllers\Controller;
use App\Models\Share;
use App\Models\File;
use App\Models\Download;
use App\Mail\shareDownloadedMail;
use App\Jobs\sendEmail;
use App\Jobs\cleanSpecificShares;
use App\Services\SettingsService;
use App\Services\ShareEdits;
use App\Services\ThumbnailService;
use App\Utils\PathGuard;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Carbon\Carbon;

class AppSharesController extends Controller
{
    use SendsShareFiles;

    private ThumbnailService $thumbnailService;

    public function __construct(ThumbnailService $thumbnailService)
    {
        $this->thumbnailService = $thumbnailService;
    }

    /**
     * List the authenticated user's shares with pagination
     * 
     * Supports filtering via `status` parameter (comma-separated):
     * - active: not expired, not deleted (default)
     * - expired: expired but not deleted
     * - deleted: deleted shares
     * - all: no filtering
     * 
     * Examples:
     * - ?status=active (default)
     * - ?status=active,expired (all non-deleted)
     * - ?status=expired (only expired)
     * - ?status=all (everything)
     */
    public function index(Request $request): JsonResponse
    {
        $user = Auth::user();

        if (!$user) {
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_UNAUTHORIZED',
                'message' => 'Unauthorized'
            ], 401);
        }

        $statusParam = $request->input('status', 'active');
        $perPage = min((int) $request->input('per_page', 20), 100); // Max 100 per page

        // Parse comma-separated status values
        $statuses = array_map('trim', explode(',', strtolower($statusParam)));

        // Include shares the user owns OR shares created for them via reverse share invites
        $query = Share::where(function ($query) use ($user) {
            $query->where('user_id', $user->id)
                ->orWhereHas('invite', function ($q) use ($user) {
                    $q->where('user_id', $user->id);
                });
        })->orderBy('created_at', 'desc')->with(['files', 'invite']);

        // Apply status filtering (unless 'all' is specified)
        if (!in_array('all', $statuses)) {
            $query->where(function ($q) use ($statuses) {
                $now = Carbon::now();
                
                if (in_array('active', $statuses)) {
                    // Active: not expired and not deleted
                    $q->orWhere(function ($active) use ($now) {
                        $active->whereNotIn('status', Share::GONE_STATUSES)
                            ->where(function ($exp) use ($now) {
                                $exp->where('expires_at', '>=', $now)
                                    ->orWhereNull('expires_at');
                            });
                    });
                }
                
                if (in_array('expired', $statuses)) {
                    // Expired: past expiry date but not deleted
                    $q->orWhere(function ($expired) use ($now) {
                        $expired->whereNotIn('status', Share::GONE_STATUSES)
                            ->where('expires_at', '<', $now);
                    });
                }
                
                if (in_array('deleted', $statuses)) {
                    // Deleted: deleted, or waiting for the cleanup job to delete it
                    $q->orWhereIn('status', Share::GONE_STATUSES);
                }
            });
        }

        $paginated = $query->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data' => [
                'shares' => $paginated->getCollection()->map(function ($share) use ($user) {
                    $formatted = $this->formatSharePrivate($share);
                    // Flag shares that were created for the user (reverse shares) vs by the user
                    $formatted['shared_with_me'] = $share->invite && $share->invite->user_id == $user->id && $share->user_id != $user->id;
                    return $formatted;
                }),
                'pagination' => [
                    'current_page' => $paginated->currentPage(),
                    'total_pages' => $paginated->lastPage(),
                    'total_items' => $paginated->total(),
                    'per_page' => $paginated->perPage(),
                ],
            ]
        ]);
    }

    /**
     * Get public share details by long_id
     */
    public function read($longId, Request $request): JsonResponse
    {
        $share = Share::where('long_id', $longId)->with(['files', 'user'])->first();

        if (!$share || $share->isGone()) {
            return response()->json([
                'status' => 'error',
                'code' => 'SHARE_NOT_FOUND',
                'message' => 'Share not found'
            ], 404);
        }

        if ($share->isPastExpiry()) {
            return response()->json([
                'status' => 'error',
                'code' => 'SHARE_EXPIRED',
                'message' => 'Share expired'
            ], 410);
        }

        if ($share->download_limit != null && $share->download_count >= $share->download_limit) {
            return response()->json([
                'status' => 'error',
                'code' => 'SHARE_DOWNLOAD_LIMIT_REACHED',
                'message' => 'Download limit reached'
            ], 410);
        }

        if (!$this->checkShareAccess($share)) {
            return response()->json([
                'status' => 'error',
                'code' => 'SHARE_NOT_FOUND',
                'message' => 'Share not found'
            ], 404);
        }

        // Without the password, a protected share only says that it's
        // protected. Its name, files, message and sender stay hidden until the
        // right password is sent. The owner, the reverse-share inviter and
        // admins don't need it, so the app can still show people their own
        // shares.
        $user = Auth::user();
        if ($share->password && !($user && $this->canManageShare($share, $user))) {
            $password = $this->sharePassword($request);

            if ($password === '') {
                return response()->json([
                    'status' => 'success',
                    'code' => 'SHARE_PASSWORD_REQUIRED',
                    'message' => 'Password required',
                    'data' => [
                        'share' => $this->formatShareLocked($share)
                    ]
                ]);
            }

            if (SharePasswords::tooManyAttempts($share)) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'SHARE_PASSWORD_LOCKED',
                    'message' => 'Too many wrong passwords. Please try again later.'
                ], 429)->header('Retry-After', SharePasswords::retryAfter($share));
            }
            if (!SharePasswords::check($share, (string) $password)) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'SHARE_PASSWORD_INVALID',
                    'message' => 'Invalid password'
                ], 401);
            }
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'share' => $this->formatSharePublic($share)
            ]
        ]);
    }

    /**
     * Download a share, or the files of it named in "files" (a zip for
     * several files, the file itself for one)
     *
     * The password goes in the X-Share-Password header. A password
     * parameter still works for older app builds.
     */
    public function download($longId, Request $request)
    {
        $share = Share::where('long_id', $longId)->with('files')->first();

        if (!$share || $share->isGone()) {
            return response()->json([
                'status' => 'error',
                'code' => 'SHARE_NOT_FOUND',
                'message' => 'Share not found'
            ], 404);
        }

        if ($share->password) {
            $password = $this->sharePassword($request);
            if ($password === '') {
                return response()->json([
                    'status' => 'error',
                    'code' => 'SHARE_PASSWORD_REQUIRED',
                    'message' => 'Password required'
                ], 401);
            }
            if (SharePasswords::tooManyAttempts($share)) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'SHARE_PASSWORD_LOCKED',
                    'message' => 'Too many wrong passwords. Please try again later.'
                ], 429)->header('Retry-After', SharePasswords::retryAfter($share));
            }
            if (!SharePasswords::check($share, (string) $password)) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'SHARE_PASSWORD_INVALID',
                    'message' => 'Invalid password'
                ], 401);
            }
        }

        if ($share->isPastExpiry()) {
            return response()->json([
                'status' => 'error',
                'code' => 'SHARE_EXPIRED',
                'message' => 'Share expired'
            ], 410);
        }

        if (!$this->checkShareAccess($share)) {
            return response()->json([
                'status' => 'error',
                'code' => 'SHARE_ACCESS_DENIED',
                'message' => 'Access denied'
            ], 403);
        }

        // Every file, or the ones named in "files" (ids, comma-separated or
        // an array). One file is sent as itself and several as a zip that is
        // written as it goes out.
        $files = $this->requestedShareFiles($request, $share);
        if ($files->isEmpty()) {
            return response()->json([
                'status' => 'error',
                'code' => 'FILE_NOT_FOUND',
                'message' => 'None of those files are in this share'
            ], 404);
        }

        // The download limit is checked when the download is counted, so
        // that the rest of a broken download can still be fetched after the
        // last allowed one has started.
        $response = $this->sendShareFiles($request, $share, $files);

        if ($response === 'limit') {
            return response()->json([
                'status' => 'error',
                'code' => 'SHARE_DOWNLOAD_LIMIT_REACHED',
                'message' => 'Download limit reached'
            ], 410);
        }

        if ($response === 'missing') {
            return response()->json([
                'status' => 'error',
                'code' => 'SHARE_FILE_NOT_FOUND',
                'message' => 'File not found'
            ], 404);
        }

        return $response;
    }

    /**
     * Download a specific file from a multi-file share
     */
    public function downloadFile($longId, $filePath, Request $request)
    {
        $share = Share::where('long_id', $longId)->with('files')->first();

        if (!$share || $share->isGone()) {
            return response()->json([
                'status' => 'error',
                'code' => 'SHARE_NOT_FOUND',
                'message' => 'Share not found'
            ], 404);
        }

        if ($share->password) {
            $password = $this->sharePassword($request);
            if ($password === '') {
                return response()->json([
                    'status' => 'error',
                    'code' => 'SHARE_PASSWORD_REQUIRED',
                    'message' => 'Password required'
                ], 401);
            }
            if (SharePasswords::tooManyAttempts($share)) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'SHARE_PASSWORD_LOCKED',
                    'message' => 'Too many wrong passwords. Please try again later.'
                ], 429)->header('Retry-After', SharePasswords::retryAfter($share));
            }
            if (!SharePasswords::check($share, (string) $password)) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'SHARE_PASSWORD_INVALID',
                    'message' => 'Invalid password'
                ], 401);
            }
        }

        if ($share->isPastExpiry()) {
            return response()->json([
                'status' => 'error',
                'code' => 'SHARE_EXPIRED',
                'message' => 'Share expired'
            ], 410);
        }

        if (!$this->checkShareAccess($share)) {
            return response()->json([
                'status' => 'error',
                'code' => 'SHARE_ACCESS_DENIED',
                'message' => 'Access denied'
            ], 403);
        }

        // Decode the filepath
        $filePath = urldecode($filePath);

        $foundFile = null;
        foreach ($share->files as $file) {
            $expectedPath = $file->full_path ? $file->full_path . '/' . $file->display_name : $file->display_name;
            if ($filePath === $expectedPath || $filePath === $file->display_name) {
                $foundFile = $file;
                break;
            }
        }

        if (!$foundFile) {
            return response()->json([
                'status' => 'error',
                'code' => 'FILE_NOT_FOUND',
                'message' => 'File not found'
            ], 404);
        }

        $response = $this->sendShareFiles($request, $share, collect([$foundFile]));

        if ($response === 'limit') {
            return response()->json([
                'status' => 'error',
                'code' => 'SHARE_DOWNLOAD_LIMIT_REACHED',
                'message' => 'Download limit reached'
            ], 410);
        }

        if ($response === 'missing') {
            return response()->json([
                'status' => 'error',
                'code' => 'FILE_NOT_FOUND',
                'message' => 'File not found'
            ], 404);
        }

        return $response;
    }

    /**
     * Expire a share immediately
     */
    public function expire($shareId): JsonResponse
    {
        $user = Auth::user();

        if (!$user) {
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_UNAUTHORIZED',
                'message' => 'Unauthorized'
            ], 401);
        }

        $share = Share::where('id', $shareId)->first();

        if (!$share) {
            return response()->json([
                'status' => 'error',
                'code' => 'SHARE_NOT_FOUND',
                'message' => 'Share not found'
            ], 404);
        }

        if (!$this->canManageShare($share, $user)) {
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_FORBIDDEN',
                'message' => 'You do not have permission to manage this share'
            ], 403);
        }

        if ($share->isGone()) {
            return response()->json([
                'status' => 'error',
                'code' => 'SHARE_DELETED',
                'message' => 'Share is pending deletion or deleted'
            ], 422);
        }

        $share->expires_at = Carbon::now();
        $share->save();

        return response()->json([
            'status' => 'success',
            'message' => 'Share expired',
            'data' => [
                'share' => $this->formatSharePrivate($share)
            ]
        ]);
    }

    /**
     * Change a share's name and message. Either field may be left out; an
     * empty one clears it. The link stays the same.
     */
    public function updateDetails($shareId, Request $request, ShareEdits $edits): JsonResponse
    {
        [$share, $error] = $this->editableShare($shareId);
        if ($error) {
            return $error;
        }

        $validator = Validator::make($request->all(), [
            'name' => ['sometimes', 'nullable', 'string', 'max:' . ShareEdits::NAME_MAX],
            'description' => ['sometimes', 'nullable', 'string', 'max:' . ShareEdits::DESCRIPTION_MAX],
        ]);
        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'code' => 'VALIDATION_ERROR',
                'message' => 'Validation failed',
                'data' => ['errors' => $validator->errors()],
            ], 422);
        }

        $edits->updateDetails($share, $request->only(['name', 'description']));

        return response()->json([
            'status' => 'success',
            'message' => 'Share updated',
            'data' => ['share' => $this->formatSharePrivate($share->fresh('files'))],
        ]);
    }

    /**
     * Rename one file of a share. The share link stays the same; a direct
     * link to the file itself changes with its name.
     */
    public function renameFile($shareId, $fileId, Request $request, ShareEdits $edits): JsonResponse
    {
        [$share, $error] = $this->editableShare($shareId);
        if ($error) {
            return $error;
        }

        $file = $share->files()->where('id', $fileId)->first();
        if (!$file) {
            return response()->json([
                'status' => 'error',
                'code' => 'FILE_NOT_FOUND',
                'message' => 'File not found',
            ], 404);
        }

        $result = $edits->renameFile($share, $file, (string) $request->input('name', ''));
        if ($result !== null) {
            return response()->json([
                'status' => 'error',
                'code' => $result,
                'message' => match ($result) {
                    ShareEdits::INVALID_NAME => 'That name can\'t be used',
                    ShareEdits::NAME_TAKEN => 'Another file in this folder has that name',
                    ShareEdits::SHARE_STILL_ZIPPED => 'This share is still being converted. Try again later',
                    default => 'The share is being changed. Try again in a moment',
                },
            ], $result === ShareEdits::INVALID_NAME ? 422 : 409);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'File renamed',
            'data' => ['share' => $this->formatSharePrivate($share->fresh('files'))],
        ]);
    }

    /** The share, if the signed-in user may change it; else an error response. */
    private function editableShare($shareId): array
    {
        $user = Auth::user();
        if (!$user) {
            return [null, response()->json(['status' => 'error', 'code' => 'AUTH_UNAUTHORIZED', 'message' => 'Unauthorized'], 401)];
        }
        $share = Share::where('id', $shareId)->first();
        if (!$share) {
            return [null, response()->json(['status' => 'error', 'code' => 'SHARE_NOT_FOUND', 'message' => 'Share not found'], 404)];
        }
        if (!$this->canManageShare($share, $user)) {
            return [null, response()->json(['status' => 'error', 'code' => 'AUTH_FORBIDDEN', 'message' => 'You do not have permission to manage this share'], 403)];
        }
        if ($share->isGone()) {
            return [null, response()->json(['status' => 'error', 'code' => 'SHARE_DELETED', 'message' => 'Share is pending deletion or deleted'], 422)];
        }
        return [$share, null];
    }

    /**
     * Extend a share's expiration
     */
    public function extend($shareId, Request $request): JsonResponse
    {
        $user = Auth::user();

        if (!$user) {
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_UNAUTHORIZED',
                'message' => 'Unauthorized'
            ], 401);
        }

        $share = Share::where('id', $shareId)->first();

        if (!$share) {
            return response()->json([
                'status' => 'error',
                'code' => 'SHARE_NOT_FOUND',
                'message' => 'Share not found'
            ], 404);
        }

        if (!$this->canManageShare($share, $user)) {
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_FORBIDDEN',
                'message' => 'You do not have permission to manage this share'
            ], 403);
        }

        if ($share->isGone()) {
            return response()->json([
                'status' => 'error',
                'code' => 'SHARE_DELETED',
                'message' => 'Share is pending deletion or deleted'
            ], 422);
        }

        // A share with no expiry (an admin can set this on the web) would get
        // a date from now + days, which shortens it. Refuse instead.
        if ($share->expires_at === null) {
            return response()->json([
                'status' => 'error',
                'code' => 'SHARE_NO_EXPIRY',
                'message' => 'Share has no expiry date to extend'
            ], 422);
        }

        // Optional days parameter, default to 7. Clamp it to at least one day
        // and at most the admin's max expiry (or a year if no max is set), so
        // a huge value can't push the date out of range.
        $maxDays = (int) ((new SettingsService())->get('max_expiry_time') ?: 365);
        $days = max(1, min($maxDays, (int) $request->input('days', 7)));

        $share->expires_at = Carbon::now()->addDays($days);
        $share->save();

        return response()->json([
            'status' => 'success',
            'message' => 'Share extended',
            'data' => [
                'share' => $this->formatSharePrivate($share),
                'new_expires_at' => $share->expires_at,
            ]
        ]);
    }

    /**
     * Set download limit on a share
     */
    public function setDownloadLimit($shareId, Request $request): JsonResponse
    {
        $user = Auth::user();

        if (!$user) {
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_UNAUTHORIZED',
                'message' => 'Unauthorized'
            ], 401);
        }

        $share = Share::where('id', $shareId)->first();

        if (!$share) {
            return response()->json([
                'status' => 'error',
                'code' => 'SHARE_NOT_FOUND',
                'message' => 'Share not found'
            ], 404);
        }

        if (!$this->canManageShare($share, $user)) {
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_FORBIDDEN',
                'message' => 'You do not have permission to manage this share'
            ], 403);
        }

        if ($share->isGone()) {
            return response()->json([
                'status' => 'error',
                'code' => 'SHARE_DELETED',
                'message' => 'Share is pending deletion or deleted'
            ], 422);
        }

        $limit = $request->input('limit');

        if ($limit == -1 || $limit === null) {
            $share->download_limit = null;
        } else {
            $share->download_limit = $limit;
        }
        $share->save();

        return response()->json([
            'status' => 'success',
            'message' => 'Download limit updated',
            'data' => [
                'share' => $this->formatSharePrivate($share)
            ]
        ]);
    }

    /**
     * Prune (delete) all expired shares for the current user
     */
    public function prune(): JsonResponse
    {
        $user = Auth::user();

        if (!$user) {
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_UNAUTHORIZED',
                'message' => 'Unauthorized'
            ], 401);
        }

        // Include shares the user owns OR shares created for them via reverse share invites
        $shares = Share::where(function ($query) use ($user) {
            $query->where('user_id', $user->id)
                ->orWhereHas('invite', function ($q) use ($user) {
                    $q->where('user_id', $user->id);
                });
        })->where('status', '!=', 'deleted')
          ->where(function ($q) {
              $q->where('expires_at', '<', Carbon::now())
                ->orWhere('status', 'pending_deletion');
          })->get();

        cleanSpecificShares::dispatch($shares->pluck('id')->toArray(), $user->id);

        return response()->json([
            'status' => 'success',
            'message' => 'Expired shares scheduled for deletion',
            'data' => [
                'deleted_count' => $shares->count(),
                'shares' => $shares->map(function ($share) {
                    return $this->formatSharePrivate($share);
                }),
            ]
        ]);
    }

    /**
     * Check if a user can manage a share
     */
    private function canManageShare(Share $share, $user): bool
    {
        // Admins can manage any share
        if ($user->admin) {
            return true;
        }

        // User is the owner of the share
        if ($share->user_id == $user->id) {
            return true;
        }

        // User created the invite that resulted in this share
        if ($share->invite && $share->invite->user_id == $user->id) {
            return true;
        }

        return false;
    }

    /**
     * Check if the current request has access to a non-public share
     */
    private function checkShareAccess(Share $share): bool
    {
        if (!$share->public) {
            // For App API, check Authorization header
            $user = Auth::user();

            if (!$user) {
                return false;
            }

            $allowedUser = $share->invite->user ?? null;
            if ($allowedUser && $allowedUser->id == $user->id) {
                return true;
            } else {
                return false;
            }
        }
        return true;
    }

    /**
     * The share password sent with a request. The X-Share-Password header is
     * preferred, since a query string ends up in access logs. A password
     * parameter (query or body) is still read for older app builds.
     */
    private function sharePassword(Request $request): string
    {
        $password = $request->header('X-Share-Password');

        if ($password === null || $password === '') {
            $password = $request->input('password');
        }

        return is_string($password) ? $password : '';
    }

    /**
     * What a password-protected share shows before the password is sent.
     */
    private function formatShareLocked(Share $share): array
    {
        return [
            'long_id' => $share->long_id,
            'locked' => true,
            'password_protected' => true,
            'expires_at' => $share->expires_at,
        ];
    }

    /**
     * Format share for public display
     */
    private function formatSharePublic(Share $share): array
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
            'expired' => $share->expires_at ? Carbon::parse($share->expires_at)->isPast() : false,
            'deleted' => $share->isGone(),
            'pending_deletion' => $share->status === 'pending_deletion',
            'deletes_at' => $share->deletes_at,
            'files' => $share->files->map(function ($file) {
                return [
                    'id' => $file->id,
                    'name' => $file->display_name,
                    'size' => $file->size,
                    'type' => $file->type,
                    'full_path' => $file->full_path,
                    'created_at' => $file->created_at,
                    'updated_at' => $file->updated_at
                ];
            }),
            'user' => [
                'name' => $share->user ? $share->user->name : 'Guest User',
            ],
            'password_protected' => $share->password ? true : false
        ];
    }

    /**
     * Format share for private display (owner view)
     */
    private function formatSharePrivate(Share $share): array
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
            'expired' => $share->expires_at ? Carbon::parse($share->expires_at)->isPast() : false,
            'deleted' => $share->isGone(),
            'pending_deletion' => $share->status === 'pending_deletion',
            'deletes_at' => $share->deletes_at,
            'public' => (bool) $share->public,
            'path' => $share->path,
            'created_at' => $share->created_at,
            'updated_at' => $share->updated_at,
            'password_protected' => $share->password ? true : false,
            'files' => $share->files->map(function ($file) use ($share) {
                $data = [
                    'id' => $file->id,
                    'name' => $file->display_name,
                    'size' => $file->size,
                    'type' => $file->type,
                    'full_path' => $file->full_path,
                    'created_at' => $file->created_at,
                    'updated_at' => $file->updated_at,
                ];
                if ($this->thumbnailService->canGenerateThumbnail($file->type, $file->name)) {
                    $data['thumbnail_url'] = '/api/app/v1/shares/' . $share->id . '/files/' . $file->id . '/thumb';
                }
                return $data;
            }),
        ];
    }

    /**
     * Create a download record and send notification email
     */
    /**
     * Count a download and record it. Returns null, and counts nothing, if
     * the share has reached its download limit.
     *
     * The count goes up in a single UPDATE that only matches while the share
     * is under its limit, so downloads started at the same moment can't all
     * slip through the earlier check.
     */
    private function createDownloadRecord(Share $share): ?Download
    {
        $claimed = Share::whereKey($share->id)
            ->where(function ($query) {
                $query->whereNull('download_limit')->orWhereColumn('download_count', '<', 'download_limit');
            })
            ->increment('download_count');

        if (!$claimed) {
            return null;
        }

        $share->download_count = (int) Share::whereKey($share->id)->value('download_count');
        $share->syncOriginalAttribute('download_count');

        $download = Download::create([
            'share_id' => $share->id,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent()
        ]);

        if ($share->download_count === 1) {
            $this->sendShareDownloadedEmail($share);
        }

        // The email only goes out for the first download. Notification
        // channels hear about every one that is counted.
        \App\Services\Notifications\NotificationEvents::shareDownloaded($share);

        return $download;
    }

    /**
     * Send email notification when share is first downloaded
     */
    private function sendShareDownloadedEmail(Share $share): void
    {
        $settingsService = new SettingsService();
        $sendEmail = $settingsService->get('emails_share_downloaded_enabled');
        if ($sendEmail == 'true' && $share->user) {
            sendEmail::dispatch($share->user->email, shareDownloadedMail::class, ['share' => $share]);
        }
    }

    /**
     * Get thumbnail for a file in a share
     */
    public function fileThumbnail($shareId, $fileId)
    {
        $user = Auth::user();

        if (!$user) {
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_UNAUTHORIZED',
                'message' => 'Unauthorized'
            ], 401);
        }

        $share = Share::where('id', $shareId)->with('files')->first();

        if (!$share || $share->isGone()) {
            return response()->json([
                'status' => 'error',
                'code' => 'SHARE_NOT_FOUND',
                'message' => 'Share not found'
            ], 404);
        }

        if (!$this->canManageShare($share, $user)) {
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_FORBIDDEN',
                'message' => 'You do not have permission to access this share'
            ], 403);
        }

        // Find the file
        $file = $share->files->firstWhere('id', $fileId);
        if (!$file) {
            return response()->json([
                'status' => 'error',
                'code' => 'FILE_NOT_FOUND',
                'message' => 'File not found'
            ], 404);
        }

        // Check if file type supports thumbnails
        if (!$this->thumbnailService->canGenerateThumbnail($file->type, $file->name)) {
            return response()->json([
                'status' => 'error',
                'code' => 'THUMBNAIL_NOT_SUPPORTED',
                'message' => 'Thumbnail not supported for this file type'
            ], 400);
        }

        $size = (string) request()->query('size', 'small');
        $thumbPath = $this->thumbnailService->shareFileThumbnail($share, $file, $size);

        if (!$thumbPath) {
            return response()->json([
                'status' => 'error',
                'code' => 'THUMBNAIL_GENERATION_FAILED',
                'message' => 'Failed to generate thumbnail'
            ], 500);
        }

        return $this->thumbnailService->fileResponseWithCaching($thumbPath, 'image/webp');
    }
}
