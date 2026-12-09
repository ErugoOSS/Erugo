<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SendsShareFiles;
use App\Support\SharePasswords;
use App\Support\ShareRecipientAccess;
use App\Support\AuthTokens;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use App\Models\Share;
use App\Models\File;
use Carbon\Carbon;
use App\Haikunator;
use App\Models\Setting;
use App\Models\User;
use App\Models\Download;
use App\Mail\shareDownloadedMail;
use App\Jobs\sendEmail;
use App\Services\SettingsService;
use App\Services\ThumbnailService;
use Illuminate\Support\Facades\RateLimiter;
use App\Services\PatternGenerator;
use App\Jobs\cleanSpecificShares;
use App\Utils\PathGuard;
use App\Jobs\RecalculatePhysicalStorage;
use App\Jobs\ComputeFileChecksums;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class SharesController extends Controller
{
  use SendsShareFiles;

  public function read($shareId)
  {
    $share = Share::where('long_id', $shareId)->with(['files', 'user'])->first();
    if (!$share) {
      return response()->json([
        'status' => 'error',
        'message' => 'Share not found'
      ], 404);
    }

    if ($share->isGone()) {
      return response()->json([
        'status' => 'error',
        'message' => 'Share not found'
      ], 404);
    }

    if ($share->isPastExpiry()) {
      return response()->json([
        'status' => 'error',
        'message' => 'Share expired'
      ], 410);
    }

    if ($share->download_limit != null && $share->download_count >= $share->download_limit) {
      return response()->json([
        'status' => 'error',
        'message' => 'Download limit reached'
      ], 410);
    }

    if (!$this->checkShareAccess($share)) {
      return response()->json([
        'status' => 'error',
        'message' => 'Share not found'
      ], 404);
    }

    // A share only its recipients can download says no more than a protected
    // one until a recipient's token comes in the X-Share-Access header.
    $holder = $this->recipientHolder($share);
    if ($holder === null) {
      return response()->json([
        'status' => 'success',
        'message' => 'Recipient verification required',
        'data' => [
          'share' => $this->formatShareLocked($share, false)
        ]
      ]);
    }

    // Without the password, a protected share only says that it's protected.
    // Its name, files, message and sender stay hidden until the right password
    // comes in the X-Share-Password header.
    if ($share->password) {
      $password = (string) request()->header('X-Share-Password', '');

      if ($password === '') {
        return response()->json([
          'status' => 'success',
          'message' => 'Password required',
          'data' => [
            'share' => $this->formatShareLocked($share)
          ]
        ]);
      }

      if (SharePasswords::tooManyAttempts($share)) {
        return response()->json([
          'status' => 'error',
          'message' => 'Too many wrong passwords. Please try again later.'
        ], 429)->header('Retry-After', SharePasswords::retryAfter($share));
      }

      if (!SharePasswords::check($share, $password)) {
        return response()->json([
          'status' => 'error',
          'message' => 'Invalid password'
        ], 401);
      }
    }

    return response()->json([
      'status' => 'success',
      'message' => 'Share found',
      'data' => [

        'share' => $this->formatSharePublic($share, $holder)

      ]
    ]);
  }

  /** $recipientVerified: false while a share only its recipients can download still waits for proof. */
  private function formatShareLocked(Share $share, bool $recipientVerified = true)
  {
    return [
      'locked' => true,
      'password_protected' => $share->password !== null,
      'recipients_only' => $share->isRecipientsOnly(),
      'recipient_verified' => $recipientVerified,
      'expires_at' => $share->expires_at,
    ];
  }

  private function formatSharePublic(Share $share, string $holder = '')
  {
    $thumbnails = app(ThumbnailService::class);
    // A protected share's thumbnails load in <img> tags, which can't send
    // the password or access header, so their URLs carry a short-lived token instead.
    $thumbQuery = $this->needsThumbnailToken($share) ? '?t=' . SharePasswords::thumbnailToken($share, $holder) : '';

    return [
      'id' => $share->id,
      'name' => $share->name,
      'description' => $share->description,
      'expires_at' => $share->expires_at,
      'download_limit' => $share->download_limit,
      'download_count' => $share->download_count,
      'size' => $share->size,
      'file_count' => $share->file_count,
      'files' => $share->files->map(function ($file) use ($share, $thumbnails, $thumbQuery) {
        return [
          'id' => $file->id,
          'name' => $file->display_name, // Show original filename to users
          'size' => $file->size,
          'type' => $file->type,
          'full_path' => $file->full_path,
          'created_at' => $file->created_at,
          'updated_at' => $file->updated_at,
          'thumbnail_url' => $thumbnails->canGenerateThumbnail($file->type, $file->name)
            ? '/api/shares/' . $share->long_id . '/files/' . $file->id . '/thumb' . $thumbQuery
            : null,
        ];
      }),
      'user' => [
        'name' => $share->user ? $share->user->name : 'Guest User',
      ],
      'status' => $share->status,
      'updated_at' => $share->updated_at,
      'password_protected' => $share->password ? true : false
    ];
  }

  private function formatSharePrivate(Share $share)
  {
    $share->password_protected = $share->password ? true : false;
    return $share;
  }

  /**
   * Check if a user can manage a share.
   * A user can manage a share if they are an admin, the owner, or if they created the invite for this share.
   */
  private function canManageShare(Share $share, $user): bool
  {
    return $user->admin || $share->isOwnedBy($user);
  }

  private function checkShareAccess(Share $share)
  {
    if (!$share->public) {
      //get token from cookie
      $refreshToken = request()->cookie('refresh_token');

      if (!$refreshToken) {
        return false;
      }
      $user = Auth::setToken($refreshToken)->user();


      if (!$user) {
        return false;
      }
      $allowedUser = $share->invite->user;
      if ($user && $allowedUser && $allowedUser->id == $user->id) {
        return true;
      } else {
        return false;
      }
    }
    return true;
  }

  private function needsThumbnailToken(Share $share): bool
  {
    return $share->password !== null || $share->isRecipientsOnly();
  }

  /**
   * A share only its recipients can download opens for a recipient's token,
   * and for its owner (or whoever asked for it through a reverse share)
   * signed in on this browser, who isn't on the list but must see it.
   */
  /** Who the request gets in as (ShareRecipientAccess::holder), or null when it doesn't. */
  private function recipientHolder(Share $share): ?string
  {
    // The owner is recognised by the refresh cookie, the only credential a page load carries
    return ShareRecipientAccess::holder($share, request(), fn () => AuthTokens::userFromRefreshToken(request()->cookie('refresh_token')));
  }

  /**
   * Email a download code to an address, if it's one of the share's
   * recipients. The answer is the same either way.
   */
  public function requestAccessCode(Request $request, $shareId)
  {
    $validator = Validator::make($request->all(), ['email' => ['required', 'email', 'max:255']]);
    if ($validator->fails()) {
      return response()->json(['status' => 'error', 'message' => 'Validation failed', 'data' => ['errors' => $validator->errors()]], 422);
    }

    $share = $this->openRecipientsOnlyShare($shareId);
    if ($share) {
      ShareRecipientAccess::sendCode($share, (string) $request->email);
    }

    return response()->json([
      'status' => 'success',
      'message' => 'If this address may download the files, a code is on its way.'
    ]);
  }

  /** Swap a download code for an access token. */
  public function verifyAccessCode(Request $request, $shareId)
  {
    $validator = Validator::make($request->all(), [
      'email' => ['required', 'email', 'max:255'],
      'code' => ['required', 'string', 'max:20'],
    ]);
    if ($validator->fails()) {
      return response()->json(['status' => 'error', 'message' => 'Validation failed', 'data' => ['errors' => $validator->errors()]], 422);
    }

    $share = $this->openRecipientsOnlyShare($shareId);
    $token = $share ? ShareRecipientAccess::checkCode($share, (string) $request->email, (string) $request->code) : null;
    if (!$token) {
      return response()->json(['status' => 'error', 'message' => 'Invalid or expired code'], 401);
    }

    return response()->json([
      'status' => 'success',
      'data' => [
        'access' => $token,
        'expires_in' => ShareRecipientAccess::ACCESS_SECONDS,
      ]
    ]);
  }

  /** The share, when it can still be downloaded and only by its recipients. */
  private function openRecipientsOnlyShare($shareId): ?Share
  {
    $share = Share::where('long_id', $shareId)->first();
    if (!$share || $share->isGone() || $share->isPastExpiry() || !$share->isRecipientsOnly()) {
      return null;
    }

    return $share;
  }

  public function download($shareId)
  {

    $share = Share::where('long_id', $shareId)->with('files')->first();
    if (!$share) {
      return redirect()->to('/shares/' . $shareId);
    }

    if ($share->isGone()) {
      return redirect()->to('/shares/' . $shareId);
    }

    if ($this->recipientHolder($share) === null) {
      return redirect()->to('/shares/' . $shareId . '?error=verification_required');
    }

    if ($share->password) {
      $password = request()->input('password');
      if (!$password) {
        return redirect()->to('/shares/' . $shareId . '?error=password_required');
      }
      if (SharePasswords::tooManyAttempts($share)) {
        return redirect()->to('/shares/' . $shareId . '?error=too_many_attempts');
      }
      if (!SharePasswords::check($share, (string) $password)) {
        return redirect()->to('/shares/' . $shareId . '?error=invalid_password');
      }
    }

    if ($share->isPastExpiry()) {
      return redirect()->to('/shares/' . $shareId);
    }

    if (!$this->checkShareAccess($share)) {
      return redirect()->to('/shares/' . $shareId);
    }

    // Every file, or the ones picked on the share page (?files=1,2,3). One
    // file is sent as itself and several as a zip written as it goes out.
    $files = $this->requestedShareFiles(request(), $share);
    if ($files->isEmpty()) {
      return redirect()->to('/shares/' . $shareId);
    }

    // The download limit is checked when the download is counted, so that
    // the rest of a broken download can still be fetched after the last
    // allowed one has started.
    $response = $this->sendShareFiles(request(), $share, $files);

    if ($response === 'limit') {
      return redirect()->to('/shares/' . $shareId);
    }

    if ($response === 'missing') {
      return view('shares.failed', [
        'share' => $share,
        'settings' => $this->getSettings()
      ]);
    }

    return $response;
  }

  /**
   * Thumbnail of one file, for the share page. Open to whoever can read the
   * share: a protected share needs the token that read() hands out once the
   * password has been given. Doesn't count as a download.
   *
   * Every refusal is a plain 404, so this says no more about a share than
   * read() does.
   */
  public function fileThumbnail(ThumbnailService $thumbnails, $shareId, $fileId)
  {
    // Wrong share names are counted like lookups, so links can't be guessed
    // here any faster than through read().
    $missKey = 'share-thumb-miss:' . request()->ip();
    if (RateLimiter::tooManyAttempts($missKey, 60)) {
      return response()->json(['error' => 'Too many requests'], 429)
        ->header('Retry-After', RateLimiter::availableIn($missKey));
    }

    $notFound = response()->json(['error' => 'Not found'], 404);

    $share = Share::where('long_id', $shareId)->with('files')->first();
    if (!$share || $share->isGone()) {
      RateLimiter::hit($missKey, 60);
      return $notFound;
    }

    if ($share->isPastExpiry()
      || ($share->download_limit != null && $share->download_count >= $share->download_limit)
      || !$this->checkShareAccess($share)) {
      return $notFound;
    }

    // The token names who the page was opened for, so a recipient who has
    // been removed since loses the thumbnails too
    $holder = $this->needsThumbnailToken($share) ? SharePasswords::checkThumbnailToken($share, (string) request()->query('t', '')) : '';
    if ($holder === null || !ShareRecipientAccess::stillHolds($share, $holder)) {
      return $notFound;
    }

    $file = $share->files->firstWhere('id', (int) $fileId);
    if (!$file) {
      return $notFound;
    }

    // The large size is close to the real thing for a photo, so a share with
    // a download limit only gets the smaller ones.
    $size = (string) request()->query('size', 'small');
    if ($size === 'large' && $share->download_limit != null) {
      $size = 'medium';
    }

    $thumbPath = $thumbnails->shareFileThumbnail($share, $file, $size);
    if (!$thumbPath) {
      return $notFound;
    }

    $response = $thumbnails->fileResponseWithCaching($thumbPath, 'image/webp');
    // Only the open, public ones may sit in shared caches.
    if ($this->needsThumbnailToken($share) || !$share->public) {
      $response->headers->set('Cache-Control', 'private, max-age=3600');
    }

    return $response;
  }

  /**
   * Download a specific file from a multi-file share
   * The filepath can include nested directories (e.g., "folder/subfolder/file.txt")
   */
  public function downloadFile($shareId, $filepath)
  {
    $share = Share::where('long_id', $shareId)->with('files')->first();
    if (!$share || $share->isGone()) {
      return response()->json(['error' => 'Share not found'], 404);
    }

    if ($this->recipientHolder($share) === null) {
      return response()->json(['error' => 'Recipient verification required'], 403);
    }

    if ($share->password) {
      $password = request()->input('password');
      if (!$password) {
        return response()->json(['error' => 'Password required'], 401);
      }
      if (SharePasswords::tooManyAttempts($share)) {
        return response()->json(['error' => 'Too many wrong passwords. Please try again later.'], 429)
          ->header('Retry-After', SharePasswords::retryAfter($share));
      }
      if (!SharePasswords::check($share, (string) $password)) {
        return response()->json(['error' => 'Invalid password'], 401);
      }
    }

    if ($share->isPastExpiry()) {
      return response()->json(['error' => 'Share expired'], 410);
    }

    if (!$this->checkShareAccess($share)) {
      return response()->json(['error' => 'Access denied'], 403);
    }

    // Decode the filepath (it may be URL encoded)
    $filepath = urldecode($filepath);

    $foundFile = null;
    foreach ($share->files as $file) {
      $expectedPath = $file->full_path ? $file->full_path . '/' . $file->display_name : $file->display_name;
      if ($filepath === $expectedPath || $filepath === $file->display_name) {
        $foundFile = $file;
        break;
      }
    }

    if (!$foundFile) {
      return response()->json(['error' => 'File not found'], 404);
    }

    $response = $this->sendShareFiles(request(), $share, collect([$foundFile]));

    if ($response === 'limit') {
      return response()->json(['error' => 'Download limit reached'], 410);
    }

    if ($response === 'missing') {
      return response()->json(['error' => 'File not found'], 404);
    }

    return $response;
  }

  public function myShares(Request $request)
  {
    $user = Auth::user();

    if (!$user) {
      return response()->json([
        'status' => 'error',
        'message' => 'Unauthorized'
      ], 401);
    }

    $showDeleted = $request->input('show_deleted', false);

    // Include shares the user owns OR shares created for them via reverse share invites
    $shares = Share::where(function ($query) use ($user) {
      $query->where('user_id', $user->id)
        ->orWhereHas('invite', function ($q) use ($user) {
          $q->where('user_id', $user->id);
        });
    })->orderBy('created_at', 'desc')->with(['files', 'invite']);
    if ($showDeleted === 'false') {
      $shares = $shares->where('status', '!=', 'deleted');
    }
    $shares = $shares->get();
    return response()->json([
      'status' => 'success',
      'message' => 'My shares',
      'data' => [
        'shares' => $shares->map(function ($share) use ($user) {
          $formatted = $this->formatSharePrivate($share);
          // Flag shares that were created for the user (reverse shares) vs by the user
          $formatted->shared_with_me = $share->invite && $share->invite->user_id == $user->id && $share->user_id != $user->id;
          $formatted->recipients_only = $share->isRecipientsOnly();
          return $formatted;
        })
      ]
    ]);
  }

  public function allShares(Request $request)
  {
    $user = Auth::user();

    if (!$user || !$user->admin) {
      return response()->json([
        'status' => 'error',
        'message' => 'Unauthorized'
      ], 401);
    }

    $showDeleted = $request->input('show_deleted', false);
    $userId = $request->input('user_id', null);

    $shares = Share::orderBy('created_at', 'desc')->with(['files', 'user', 'invite.user']);
    
    if ($showDeleted === 'false') {
      $shares = $shares->where('status', '!=', 'deleted');
    }
    
    if ($userId) {
      $shares = $shares->where('user_id', $userId);
    }
    
    $shares = $shares->get();
    
    return response()->json([
      'status' => 'success',
      'message' => 'All shares',
      'data' => [
        'shares' => $shares->map(function ($share) {
          $formatted = $this->formatSharePrivate($share);
          // For reverse shares, show the invite creator's info; otherwise show the share owner
          if ($share->invite && $share->invite->user) {
            $formatted->user_name = $share->invite->user->name;
            $formatted->user_email = $share->invite->user->email;
          } else {
            $formatted->user_name = $share->user ? $share->user->name : 'Unknown User';
            $formatted->user_email = $share->user ? $share->user->email : '';
          }
          return $formatted;
        })
      ]
    ]);
  }

  public function expire($shareId)
  {
    $user = Auth::user();
    if (!$user) {
      return response()->json([
        'status' => 'error',
        'message' => 'Unauthorized'
      ], 401);
    }
    $share = Share::where('id', $shareId)->first();
    if (!$share) {
      return response()->json([
        'status' => 'error',
        'message' => 'Share not found'
      ], 404);
    }
    if (!$this->canManageShare($share, $user)) {
      return response()->json([
        'status' => 'error',
        'message' => 'Unauthorized'
      ], 401);
    }
    if ($share->isGone()) {
      return response()->json([
        'status' => 'error',
        'message' => 'Share is pending deletion or deleted'
      ], 422);
    }
    $share->expires_at = Carbon::now();
    $share->save();

    return response()->json([
      'status' => 'success',
      'message' => 'Share expired',
      'data' => [
        'share' => $share
      ]
    ]);
  }

  public function extend($shareId, Request $request)
  {
    $user = Auth::user();
    if (!$user) {
      return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 401);
    }

    $share = Share::where('id', $shareId)->first();
    if (!$share) {
      return response()->json(['status' => 'error', 'message' => 'Share not found'], 404);
    }

    if (!$this->canManageShare($share, $user)) {
      return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 401);
    }

    if ($share->isGone()) {
      return response()->json(['status' => 'error', 'message' => 'Share is pending deletion or deleted'], 422);
    }

    $settingsService = new SettingsService();
    $maxExpiryDays = $settingsService->get('max_expiry_time'); // null = no limit configured

    // Nobody, admins included, can push a share more than ten years out. This
    // keeps the date in range for Carbon and the database, the same reason the
    // app API and the stats endpoint clamp their days values.
    $hardLimit = Carbon::now()->addYears(10);

    // Admin can set unlimited (null expires_at)
    if ($user->admin && $request->boolean('unlimited')) {
      $share->expires_at = null;
      $share->save();
      return response()->json(['status' => 'success', 'message' => 'Share set to no expiration', 'data' => ['share' => $share]]);
    }

    // Any user can set a specific date; non-admins are subject to max_expiry_time
    if ($request->filled('expires_at')) {
      try {
        $newExpiry = Carbon::parse((string) $request->input('expires_at'));
      } catch (\Throwable $e) {
        return response()->json(['status' => 'error', 'message' => 'Invalid date'], 422);
      }
      if ($newExpiry > $hardLimit) {
        return response()->json(['status' => 'error', 'message' => 'Date is too far in the future'], 422);
      }
      if (!$user->admin && $maxExpiryDays !== null) {
        $maxAllowed = Carbon::now()->addDays((int) $maxExpiryDays);
        if ($newExpiry > $maxAllowed) {
          return response()->json([
            'status'  => 'error',
            'message' => 'Date exceeds maximum allowed expiry time',
            'data'    => ['max_expiry_days' => (int) $maxExpiryDays]
          ], 422);
        }
      }
      $share->expires_at = $newExpiry;
      $share->save();
      return response()->json(['status' => 'success', 'message' => 'Share extended', 'data' => ['share' => $share]]);
    }

    // Relative extension: amount + unit (default: 7 days, matching original behaviour)
    $amount = (int) $request->input('amount', 7);
    $unit   = $request->input('unit', 'days');

    if ($amount < 1) {
      return response()->json(['status' => 'error', 'message' => 'Amount must be at least 1'], 422);
    }

    if (!in_array($unit, ['days', 'weeks', 'months'])) {
      return response()->json(['status' => 'error', 'message' => 'Unit must be days, weeks, or months'], 422);
    }

    // Base: current expiry or now, whichever is later (fixes bug where extending
    // a far-future share from now() would shorten it)
    $base = ($share->expires_at !== null && $share->expires_at > Carbon::now())
      ? $share->expires_at
      : Carbon::now();

    // Cap the amount at ten years' worth before handing it to Carbon, so a huge
    // number can't overflow the date.
    $amount = min($amount, match ($unit) {
      'weeks'  => 520,
      'months' => 120,
      default  => 3650,
    });

    $newExpiry = match ($unit) {
      'weeks'  => $base->copy()->addWeeks($amount),
      'months' => $base->copy()->addMonths($amount),
      default  => $base->copy()->addDays($amount),
    };

    if ($newExpiry > $hardLimit) {
      return response()->json(['status' => 'error', 'message' => 'Extension would put the share more than ten years out'], 422);
    }

    // Enforce max_expiry_time for non-admin users
    if (!$user->admin && $maxExpiryDays !== null) {
      $maxAllowed = Carbon::now()->addDays((int) $maxExpiryDays);
      if ($newExpiry > $maxAllowed) {
        return response()->json([
          'status'  => 'error',
          'message' => 'Extension would exceed maximum allowed expiry time',
          'data'    => ['max_expiry_days' => (int) $maxExpiryDays]
        ], 422);
      }
    }

    $share->expires_at = $newExpiry;
    $share->save();

    return response()->json(['status' => 'success', 'message' => 'Share extended', 'data' => ['share' => $share]]);
  }

  public function setDownloadLimit($shareId, Request $request)
  {
    $user = Auth::user();
    if (!$user) {
      return response()->json([
        'status' => 'error',
        'message' => 'Unauthorized'
      ], 401);
    }
    $share = Share::where('id', $shareId)->first();
    if (!$share) {
      return response()->json([
        'status' => 'error',
        'message' => 'Share not found'
      ], 404);
    }
    if (!$this->canManageShare($share, $user)) {
      return response()->json([
        'status' => 'error',
        'message' => 'Unauthorized'
      ], 401);
    }
    if ($request->amount == -1) {
      $share->download_limit = null;
    } else {
      $share->download_limit = $request->amount;
    }
    $share->save();
    return response()->json([
      'status' => 'success',
      'message' => 'Download limit set',
      'data' => [
        'share' => $share
      ]
    ]);
  }

  public function pruneExpiredShares()
  {
    $user = Auth::user();
    if (!$user) {
      return response()->json([
        'status' => 'error',
        'message' => 'Unauthorized'
      ], 401);
    }

    // Include shares the user owns OR shares created for them via reverse share invites
    $shares = Share::where(function ($query) use ($user) {
      $query->where('user_id', $user->id)
        ->orWhereHas('invite', function ($q) use ($user) {
          $q->where('user_id', $user->id);
        });
    })->where('status', 'pending_deletion')->get();
    cleanSpecificShares::dispatch($shares->pluck('id')->toArray(), $user->id);

    return response()->json([
      'status' => 'success',
      'message' => 'Expired shares scheduled for deletion',
      'data' => [
        'shares' => $shares
      ]
    ]);
  }


  /**
   * Mark a share as pending deletion. The share link stops working immediately.
   * Files are cleaned up when an admin runs "Delete immediately" (F5) or the
   * scheduled cleanup job processes pending_deletion shares.
   * Both the share owner and admins may call this.
   */
  public function requestDeletion($shareId)
  {
    $user = Auth::user();
    if (!$user) {
      return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 401);
    }

    $share = Share::where('id', $shareId)->first();
    if (!$share) {
      return response()->json(['status' => 'error', 'message' => 'Share not found'], 404);
    }

    if (!$this->canManageShare($share, $user)) {
      return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 401);
    }

    if ($share->isGone()) {
      return response()->json(['status' => 'error', 'message' => 'Share is already pending deletion or deleted'], 422);
    }

    $share->status = 'pending_deletion';
    $share->deletion_requested_at = Carbon::now();
    $share->deletion_requested_by = $user->admin ? 'admin' : 'user';
    $share->save();

    return response()->json([
      'status' => 'success',
      'message' => 'Share marked for deletion',
      'data' => ['share' => $share]
    ]);
  }

  /**
   * Undo a pending deletion request. Restores the share to 'ready' status
   * so the link becomes active again. Only valid while status is still
   * 'pending_deletion' (i.e. before files have been cleaned up).
   */
  public function undoDeletion($shareId)
  {
    $user = Auth::user();
    if (!$user) {
      return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 401);
    }

    $share = Share::where('id', $shareId)->first();
    if (!$share) {
      return response()->json(['status' => 'error', 'message' => 'Share not found'], 404);
    }

    if (!$this->canManageShare($share, $user)) {
      return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 401);
    }

    if ($share->status !== 'pending_deletion') {
      return response()->json(['status' => 'error', 'message' => 'Share is not pending deletion'], 422);
    }

    // A deletion an admin asked for is a takedown. Only an admin can undo it.
    if ($share->deletion_requested_by === 'admin' && !$user->admin) {
      return response()->json(['status' => 'error', 'message' => 'Only an admin can undo this deletion'], 403);
    }

    $share->status = 'ready';
    $share->deletion_requested_at = null;
    $share->deletion_requested_by = null;
    $share->save();

    return response()->json([
      'status' => 'success',
      'message' => 'Share deletion undone',
      'data' => ['share' => $share]
    ]);
  }

  /**
   * Admin: immediately delete a share's files and mark it as deleted.
   * Only valid when the share is in pending_deletion, expired, or deleted-awaiting-cleanup state.
   * Requires a typed confirmation phrase in the request body.
   */
  public function deleteImmediately($shareId, Request $request)
  {
    $user = Auth::user();
    if (!$user || !$user->admin) {
      return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 401);
    }

    $confirmation = $request->input('confirmation');
    if (trim($confirmation ?? '') !== 'DELETE') {
      return response()->json(['status' => 'error', 'message' => 'Confirmation required — type DELETE (uppercase) to confirm'], 422);
    }

    $share = Share::where('id', $shareId)->first();
    if (!$share) {
      return response()->json(['status' => 'error', 'message' => 'Share not found'], 404);
    }

    // Only allow immediate deletion for shares in an actionable state
    $actionableStatuses = ['pending_deletion', 'deleted'];
    $isExpired = $share->expires_at !== null && $share->expires_at < Carbon::now();

    if (!in_array($share->status, $actionableStatuses) && !$isExpired) {
      return response()->json([
        'status' => 'error',
        'message' => 'Share must be pending deletion or expired before it can be immediately deleted'
      ], 422);
    }

    if ($share->status === 'deleted') {
      return response()->json(['status' => 'error', 'message' => 'Share is already deleted'], 422);
    }

    $cleaned = $share->cleanFiles();

    if (!$cleaned) {
      return response()->json(['status' => 'error', 'message' => 'Failed to delete share files'], 500);
    }

    RecalculatePhysicalStorage::dispatch();

    return response()->json([
      'status' => 'success',
      'message' => 'Share deleted immediately',
      'data' => ['share' => $share]
    ]);
  }

  /**
   * Permanently remove the DB record (and any remaining child rows) for a share
   * that has already been soft-deleted. Files have already been cleaned up by
   * the deletion flow; this just removes the DB row.
   * Available to the share owner or any admin.
   */
  public function purgeShare($shareId)
  {
    $user = Auth::user();
    if (!$user) {
      return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 401);
    }

    $share = Share::where('id', $shareId)->first();
    if (!$share) {
      return response()->json(['status' => 'error', 'message' => 'Share not found'], 404);
    }

    if (!$this->canManageShare($share, $user)) {
      return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 401);
    }

    if ($share->status !== 'deleted') {
      return response()->json(['status' => 'error', 'message' => 'Only shares with status "deleted" can be purged'], 422);
    }

    // Delete all child rows before removing the share to avoid FK constraint violations.
    // Neither downloads.share_id nor files.share_id have ON DELETE CASCADE.
    Download::where('share_id', $share->id)->delete();
    $share->files()->delete();
    $share->delete();

    return response()->json([
      'status' => 'success',
      'message' => 'Share record removed',
    ]);
  }

  public function generateLongId()
  {
    $settingsService = new SettingsService();
    $mode = $settingsService->get('share_url_mode') ?? 'haiku';

    $maxAttempts = 10;
    $attempts = 0;

    $id = $this->generateIdByMode($mode, $settingsService);
    while (Share::where('long_id', $id)->exists() && $attempts < $maxAttempts) {
      $id = $this->generateIdByMode($mode, $settingsService);
      $attempts++;
    }

    if ($attempts >= $maxAttempts) {
      throw new \Exception('Unable to generate unique long_id after ' . $maxAttempts . ' attempts');
    }

    return $id;
  }

  private function generateIdByMode(string $mode, SettingsService $settingsService): string
  {
    return match ($mode) {
      'pattern' => $this->generatePatternId($settingsService),
      default => $this->generateHaikuId(),
    };
  }

  private function generateHaikuId(): string
  {
    return Haikunator::shareId();
  }

  private function generatePatternId(SettingsService $settingsService): string
  {
    $pattern = $settingsService->get('share_url_pattern') ?? '******';
    $generator = new PatternGenerator();
    
    $error = $generator->validate($pattern);
    if ($error !== null) {
      // Fallback to a safe default pattern if the configured one is invalid
      \Log::warning("Invalid share URL pattern configured: {$error}. Using default.");
      $pattern = '******';
    }
    
    return $generator->generate($pattern);
  }

  private function getSettings()
  {
    $settings = Setting::whereLike('group', 'ui%')->get();
    $indexedSettings = [];
    foreach ($settings as $setting) {
      $indexedSettings[$setting->key] = $setting->value;
    }

    //have we any users in the database?
    $userCount = User::count();
    $indexedSettings['setup_needed'] = $userCount > 0 ? 'false' : 'true';

    //grab the app url from env
    $appURL = env('APP_URL');
    $indexedSettings['api_url'] = $appURL;

    return $indexedSettings;
  }

  /**
   * Count a download and record it. Returns null, and counts nothing, if the
   * share has reached its download limit.
   *
   * The count goes up in a single UPDATE that only matches while the share is
   * under its limit, so downloads started at the same moment can't all slip
   * through the earlier check.
   */
  private function createDownloadRecord(Share $share)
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

    return $download;
  }

  private function sendShareDownloadedEmail(Share $share)
  {
    $settingsService = new SettingsService();
    $sendEmail = $settingsService->get('emails_share_downloaded_enabled');
    if ($sendEmail == 'true' && $share->user) {
      sendEmail::dispatch($share->user->email, shareDownloadedMail::class, ['share' => $share]);
    }
  }

  /**
   * Clone an existing share. File records are duplicated with the same storage_id;
   * physical files are hard-linked (falling back to copy on cross-device filesystems).
   */
  public function cloneShare(Request $request, $shareId)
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

    // A clone belongs to whoever made it, so an admin cloning someone's
    // recipients-only share would get its files. Only its owner may.
    if ($share->isRecipientsOnly() && !$share->isOwnedBy($user)) {
      return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 401);
    }

    if ($share->isGone()) {
      return response()->json(['status' => 'error', 'message' => 'Cannot clone a deleted share'], 422);
    }

    $validator = Validator::make($request->all(), ['name' => ['nullable', 'string', 'max:255']]);
    if ($validator->fails()) {
      return response()->json(['status' => 'error', 'message' => 'Validation failed', 'data' => ['errors' => $validator->errors()]], 422);
    }

    // The clone hard-links the share's loose files. A share from before
    // zips were written on download may still be packed in one, so unpack
    // that first.
    $originalFiles = $share->files()->get();

    if (!$share->unpackZip()) {
      return response()->json(['status' => 'error', 'message' => 'This share\'s files could not be unpacked'], 409);
    }

    $name      = $request->input('name') ?: $share->name;
    $longId    = $this->generateLongId();
    $clonePath = $user->id . '/' . $longId;

    $clone = Share::create([
      'user_id'        => $user->id,
      'name'           => $name,
      'description'    => $share->description,
      'path'           => $clonePath,
      'long_id'        => $longId,
      'size'           => 0,
      'file_count'     => 0,
      'status'         => 'ready',
      'expires_at'     => $share->expires_at,
      'require_email'  => $share->require_email,
      'download_limit' => $share->download_limit,
      'password'       => $share->password,
    ]);

    // The clone keeps who may download it, like its password. Nobody is
    // emailed: the clone's link goes out however its owner chooses.
    foreach ($share->recipients as $recipient) {
      $clone->recipients()->create(['email' => $recipient->email, 'name' => $recipient->name]);
    }

    $cloneDir = storage_path('app/shares/' . $clonePath);
    if (!is_dir($cloneDir)) {
      mkdir($cloneDir, 0750, true);
    }

    $sourceDir     = storage_path('app/shares/' . $share->path);
    $totalSize     = 0;

    foreach ($originalFiles as $file) {
      // Same lookup the download uses: the file must exist and resolve inside
      // the original share's folder.
      $sourcePath = PathGuard::singleShareFile($sourceDir, $file->full_path, $file->name);

      $destSubdir = trim((string) $file->full_path, '/');
      $destDir    = $cloneDir . ($destSubdir !== '' ? '/' . $destSubdir : '');

      if (!is_dir($destDir)) {
        mkdir($destDir, 0750, true);
      }

      $destFile = $destDir . '/' . $file->name;

      if ($sourcePath && PathGuard::isWithin($destDir, $cloneDir) && !file_exists($destFile)) {
        // Hard link so the clone costs no extra space. Deleting either share
        // later only removes its own link. Fall back to a copy when the
        // filesystem can't link (different devices, some network mounts).
        if (!@link($sourcePath, $destFile)) {
          copy($sourcePath, $destFile);
        }
      }

      $this->cloneFileRow($file, $clone);

      $totalSize += $file->size;
    }

    $clone->size       = $totalSize;
    $clone->file_count = $originalFiles->count();
    $clone->save();

    ComputeFileChecksums::dispatch($clone->id);
    RecalculatePhysicalStorage::dispatch();

    return response()->json([
      'status' => 'success',
      'data'   => ['share' => $clone->fresh(['files'])],
    ]);
  }

  private function cloneFileRow(File $file, Share $clone): void
  {
    File::create([
      'name'          => $file->name,
      'original_name' => $file->original_name,
      'size'          => $file->size,
      'type'          => $file->type,
      'full_path'     => $file->full_path,
      'share_id'      => $clone->id,
      'temp_path'     => null,
      'storage_id'    => $file->storage_id,
      'crc32'         => $file->crc32,
    ]);
  }
}
