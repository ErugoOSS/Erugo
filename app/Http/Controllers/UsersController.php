<?php

namespace App\Http\Controllers;

use App\Jobs\RecalculatePhysicalStorage;
use App\Services\TwoFactor;
use App\Support\AuthTokens;
use App\Support\UploadLayout;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Illuminate\Support\Facades\Password as PasswordFacade;
use App\Models\User;
use App\Services\PasswordTokens;
use App\Services\AccountActivation;
use App\Models\ReverseShareInvite;
use Illuminate\Support\Facades\Hash;
use App\Mail\accountCreatedMail;
use App\Jobs\sendEmail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class UsersController extends Controller
{
  //get the current user
  public function me()
  {
    $user = Auth::user();

    if (!$user) {
      return response()->json([
        'status' => 'error',
        'message' => 'Unauthorized'
      ], 401);
    }

  
    $user->linked_accounts = $user->authProviders->map(function ($provider) {
      return [
        'id' => $provider->id,
        'name' => $provider->name,
        'provider_user_id' => $provider->pivot->provider_user_id,
        'provider_email' => $provider->pivot->provider_email,
      ];
    });

    unset($user->authProviders);

    return response()->json([
      'status' => 'success',
      'message' => 'User fetched successfully',
      'data' => [
        'user' => $user,
      ]
    ]);
  }

  //unlink a provider from current user
  public function unlinkProvider($providerId)
  {
    $user = Auth::user();
    
    if (!$user) {
      return response()->json([
        'status' => 'error',
        'message' => 'Unauthorized'
      ], 401);
    }
    
    // Check if provider exists and is linked to user
    $linkedProvider = $user->authProviders()->where('auth_provider_id', $providerId)->first();
    if (!$linkedProvider) {
      return response()->json([
        'status' => 'error',
        'message' => 'Provider not linked to this account'
      ], 404);
    }
    
    // Check if this is the only authentication method
    // The password column is never empty, so ask whether the user has one
    // they chose (issue #344).
    if ($user->authProviders()->count() <= 1 && !$user->hasUsablePassword()) {
      return response()->json([
        'status' => 'error',
        'code' => 'CANNOT_UNLINK_ONLY_AUTH',
        'message' => 'This is your only way to sign in. Reset your password first, then unlink it.'
      ], 400);
    }
    
    try {
      $user->authProviders()->detach($providerId);
      return response()->json([
        'status' => 'success', 
        'message' => 'Provider unlinked successfully'
      ]);
    } catch (\Exception $e) {
      \Log::error('Failed to unlink provider for user ' . $user->id . ': ' . $e->getMessage());
      return response()->json([
        'status' => 'error',
        'message' => 'Failed to unlink provider'
      ], 500);
    }
  }

  //update the current user
  public function updateMe(Request $request)
  {

    $user = Auth::user();

    User::normalizeRequestEmail($request);

    // Changing the email needs the current password too. Otherwise anyone
    // holding a stolen session could move the account to their own address,
    // reset the password there and keep the account.
    $emailChanging = $request->filled('email') && $request->input('email') !== $user->email;

    $validator = Validator::make($request->all(), [
      'password' => ['sometimes', 'confirmed', Password::min(8)],
      'current_password' => [
        \Illuminate\Validation\Rule::requiredIf(fn () => $request->filled('password') || $emailChanging),
        function ($attribute, $value, $fail) {
          if (!Hash::check($value, Auth::user()->password)) {
            $fail('The current password is incorrect.');
          }
        },
      ],
      'email' => ['email', 'unique:users,email,' . $user->id],
      'name' => ['string', 'max:255'],
    ]);

    $unsetMustChangePassword = false;
    if ($request->has('password')) {
      $unsetMustChangePassword = true;
    }

    if ($validator->fails()) {
      return response()->json(
        [
          'status' => 'error',
          'message' => 'Validation failed',
          'data' => [
            'errors' => $validator->errors()
          ]
        ],
        400
      );
    }

    try {
      $data = $validator->validated();
      $oldEmail = $user->email;

      $user->fill($data);

      // A changed email isn't trusted for SSO email matching or reverse-share
      // invites until a password reset link sent to it has been used.
      if (array_key_exists('email', $data) && $user->email !== $oldEmail) {
        $user->email_unconfirmed = true;
      }

      if ($unsetMustChangePassword) {
        $user->must_change_password = false;
        // Sign out every other session. This browser gets a new refresh
        // cookie below, so it stays signed in.
        $user->token_version = (int) $user->token_version + 1;
      }

      $user->save();

      $response = response()->json([
        'status' => 'success',
        'message' => 'Profile updated successfully',
        'data' => [
          'user' => $user
        ]
      ]);

      if ($unsetMustChangePassword) {
        $minutes = (int) config('jwt.refresh_token_ttl.web');
        $response->withCookie(cookie(
          'refresh_token',
          AuthTokens::issueRefreshToken($user, $minutes),
          $minutes,
          null,
          null,
          $request->isSecure(),
          true
        ));
      }

      return $response;
    } catch (\Exception $e) {
      return response()->json(
        ['status' => 'error', 'message' => 'Failed to update profile'],
        500
      );
    }
  }


  /**
   * Save the current user's own display choices. A null value goes back to
   * the admin's default. Kept apart from updateMe, which drops empty fields
   * and asks for a password for some changes.
   */
  public function updateMyPreferences(Request $request)
  {
    $user = Auth::user();

    $validator = Validator::make($request->all(), [
      'upload_layout' => ['present', 'nullable', 'string', \Illuminate\Validation\Rule::in(UploadLayout::LAYOUTS)],
      'upload_show_my_shares' => ['present', 'nullable', 'boolean'],
    ]);

    if ($validator->fails()) {
      return response()->json([
        'status' => 'error',
        'message' => 'Validation failed',
        'data' => ['errors' => $validator->errors()],
      ], 422);
    }

    $data = $validator->validated();
    $user->upload_layout = $data['upload_layout'];
    $user->upload_show_my_shares = $data['upload_show_my_shares'] === null
      ? null
      : (bool) $data['upload_show_my_shares'];
    $user->save();

    return response()->json([
      'status' => 'success',
      'message' => 'Preferences saved',
      'data' => [
        'upload_layout' => $user->upload_layout,
        'upload_show_my_shares' => $user->upload_show_my_shares,
      ],
    ]);
  }


  //get all users
  public function index(Request $request)
  {
    $twoFactor = app(TwoFactor::class);
    $users = User::where('is_guest', false)->withExists('passkeys')->withCount('tokens as api_tokens_count')->get()
      ->each(function (User $user) use ($twoFactor) {
        $user->setAttribute('two_factor_enabled', $user->totp_enabled_at !== null || $user->passkeys_exists);
        // The admin policy requires it for this user.
        $user->setAttribute('two_factor_required', $twoFactor->isRequiredFor($user));
        $user->makeHidden(['passkeys_exists', 'totp_enabled_at']);
      });

    // User pickers only need names. The directory gets a single grouped
    // query for all rows, without loading shares or their files into PHP.
    if ($request->boolean('include_share_stats')) {
      $this->addShareStats($users);
    }

    return response()->json([
      'status' => 'success',
      'message' => 'Users fetched successfully',
      'data' => [
        'users' => $users
      ]
    ]);
  }

  private function addShareStats($users): void
  {
    // Use the same owner as the View shares filter. Expired and pending
    // shares still occupy space until cleanup marks them deleted.
    $totals = DB::table('shares')
      ->where('status', '!=', 'deleted')
      ->whereNotNull('user_id')
      ->groupBy('user_id')
      ->select('user_id')
      ->selectRaw('COUNT(*) AS share_count, SUM(file_count) AS files, SUM(size) AS file_bytes, SUM(download_count) AS downloads')
      // Match Share::getExpiredAttribute and the share list's download cap.
      ->selectRaw('SUM(CASE WHEN status != ? AND (expires_at IS NULL OR expires_at >= ?)
        AND (download_limit IS NULL OR download_count < download_limit) THEN 1 ELSE 0 END) AS active_count',
        ['pending_deletion', now()->addMinute()])
      ->get()->keyBy('user_id');

    $storage = Cache::get(RecalculatePhysicalStorage::BY_USER, []);
    foreach ($users as $user) {
      $total = $totals->get($user->id);
      $bytes = (int) ($total->file_bytes ?? 0);
      $scan = $storage[$user->id] ?? null;
      $user->setAttribute('share_stats', [
        'count' => (int) ($total->share_count ?? 0),
        'active' => (int) ($total->active_count ?? 0),
        'files' => (int) ($total->files ?? 0),
        'downloads' => (int) ($total->downloads ?? 0),
        'file_bytes' => $bytes,
        // Don't present an old scan, or a legacy zip, as current disk usage.
        'disk_bytes' => $scan && $scan['file_bytes'] === $bytes ? $scan['disk_bytes'] : null,
      ]);
    }
  }

  //create a new user
  public function create(Request $request)
  {
    $request->merge(['email' => strtolower(trim($request->email ?? ''))]);

    $validator = Validator::make($request->all(), [
      'email' => ['required', 'email', 'unique:users,email'],
      'name' => ['required', 'string', 'max:255'],
      'admin' => ['boolean']
    ]);

    if ($validator->fails()) {
      return response()->json(
        [
          'status' => 'error',
          'message' => 'Validation failed',
          'data' => [
            'errors' => $validator->errors()
          ]
        ],
        400
      );
    }

    try {
      $user = User::createAccount([
        'email' => $request->email,
        'name' => $request->name,
        'password' => Hash::make(Str::random(20)),
      ], [
        'admin' => (bool) $request->admin,
        'active' => true,
        'must_change_password' => false,
        'password_set' => false,
      ]);

      // An admin made this account, so invites sent to its address move to it.
      \App\Services\InviteTransfer::toUser($user);

      $token = PasswordTokens::createSetupToken($user);

      sendEmail::dispatch($user->email, accountCreatedMail::class, ['token' => $token, 'user' => $user]);

      return response()->json([
        'status' => 'success',
        'message' => 'User created successfully',
        'data' => [
          'user' => $user
        ]
      ]);
    } catch (\Exception $e) {
      return response()->json(
        ['status' => 'error', 'message' => 'Failed to create user'],
        500
      );
    }
  }

  //update a user
  public function update(Request $request, $id)
  {
    $user = User::find($id);

    if (!$user) {
      return response()->json(
        ['status' => 'error', 'message' => 'User not found'],
        404
      );
    }

    User::normalizeRequestEmail($request);

    $validator = Validator::make($request->all(), [
      'password' => ['confirmed', Password::min(8)],
      'email' => ['email', 'unique:users,email,' . $user->id],
      'name' => ['string', 'max:255'],
      'must_change_password' => ['boolean'],
      'admin' => ['boolean'],
    ]);

    if ($validator->fails()) {
      return response()->json(
        [
          'status' => 'error',
          'message' => 'Validation failed',
          'data' => [
            'errors' => $validator->errors()
          ]
        ],
        400
      );
    }

    try {
      $validated = $validator->validated();

      if (array_key_exists('name', $validated)) {
        $user->name = $validated['name'];
      }
      if (array_key_exists('email', $validated)) {
        $user->email = strtolower(trim($validated['email']));
      }
      if (array_key_exists('password', $validated)) {
        $user->password = $validated['password'];
      }
      if (array_key_exists('admin', $validated)) {
        $user->admin = $validated['admin'];
      }
      if (array_key_exists('must_change_password', $validated)) {
        $user->must_change_password = $validated['must_change_password'];
      }

      $user->save();

      return response()->json([
        'status' => 'success',
        'message' => 'User updated successfully',
        'data' => [
          'user' => $user
        ]
      ]);
    } catch (\Exception $e) {
      return response()->json(
        ['status' => 'error', 'message' => 'Failed to update user'],
        500
      );
    }
  }

  //delete a user
  public function delete($id)
  {
    $user = User::find($id);

    if (!$user) {
      return response()->json(
        ['status' => 'error', 'message' => 'User not found'],
        404
      );
    }

    try {
      // Collect guest users to delete (from invites created by this user)
      $guestUsersToDelete = [];
      $invitesCreatedByUser = ReverseShareInvite::where('user_id', $user->id)->get();
      foreach ($invitesCreatedByUser as $invite) {
        if ($invite->guest_user_id) {
          $guestUser = User::find($invite->guest_user_id);
          if ($guestUser && $guestUser->is_guest) {
            $guestUsersToDelete[] = $guestUser;
          }
        }
      }

      // Delete all invites created by this user first (removes FK references to guest users)
      ReverseShareInvite::where('user_id', $user->id)->delete();

      // Set guest_user_id to null where this user is the guest
      ReverseShareInvite::where('guest_user_id', $user->id)->update(['guest_user_id' => null]);

      // Now safely delete the guest users
      foreach ($guestUsersToDelete as $guestUser) {
        // Clean up any invites where this guest is referenced
        ReverseShareInvite::where('guest_user_id', $guestUser->id)->update(['guest_user_id' => null]);
        // Clean up guest user's data (shares, files, downloads)
        $this->cleanupUserData($guestUser);
        $guestUser->delete();
      }

      // Clean up all the user's data (shares, files, downloads)
      $this->cleanupUserData($user);

      // Remove any pending password reset tokens for this user
      PasswordTokens::forget($user->email);

      $user->delete();

      return response()->json([
        'status' => 'success',
        'message' => 'User deleted successfully'
      ]);
    } catch (\Exception $e) {
      \Log::error('Error deleting user ' . $user->id . ': ' . $e->getMessage());
      return response()->json(
        ['status' => 'error', 'message' => 'Failed to delete user'],
        500
      );
    }
  }

  /**
   * Clean up all data associated with a user (shares, files, downloads)
   */
  private function cleanupUserData(User $user)
  {
    // Get all shares belonging to this user
    $shares = $user->shares;

    foreach ($shares as $share) {
      // Delete download records for this share
      \App\Models\Download::where('share_id', $share->id)->delete();

      // Delete file records for this share
      \App\Models\File::where('share_id', $share->id)->delete();

      // Clean up the actual files on disk (suppress email notifications)
      $share->cleanFiles(true);

      // Delete the share record
      $share->delete();
    }
  }

  //force reset a user's password
  public function forceResetPassword($id)
  {
    $currentUser = Auth::user();
    $user = User::find($id);

    if (!$user) {
      return response()->json(
        ['status' => 'error', 'message' => 'User not found'],
        404
      );
    }

    // Don't allow admins to force reset their own password through this endpoint
    if ($currentUser->id === $user->id) {
      return response()->json(
        ['status' => 'error', 'message' => 'Cannot force reset your own password'],
        400
      );
    }

    try {
      // Set a random password to invalidate the current one
      $user->setRandomPassword();
      $user->must_change_password = true;
      $user->remember_token = null;
      // Sign the user out everywhere.
      $user->token_version = (int) $user->token_version + 1;
      $user->save();
      // API tokens too. Otherwise one made by whoever got into the
      // account would work again as soon as the new password is set.
      $user->tokens()->delete();

      // Send password reset email
      $token = PasswordFacade::createToken($user);
      sendEmail::dispatch($user->email, \App\Mail\passwordResetMail::class, ['token' => $token, 'user' => $user]);

      return response()->json([
        'status' => 'success',
        'message' => 'Password reset forced successfully. User will receive an email to set a new password.'
      ]);
    } catch (\Exception $e) {
      \Log::error('Error forcing password reset for user ' . $user->id . ': ' . $e->getMessage());
      return response()->json(
        ['status' => 'error', 'message' => 'Failed to force password reset'],
        500
      );
    }
  }


  //activate an account by hand
  public function activate($id)
  {
    $user = User::where('is_guest', false)->find($id);

    if (!$user) {
      return response()->json(['status' => 'error', 'message' => 'User not found'], 404);
    }

    AccountActivation::activate($user);

    return response()->json([
      'status' => 'success',
      'message' => 'Account activated',
      'data' => ['user' => $user->fresh()]
    ]);
  }

  //email an inactive account's owner a new verification code
  public function resendActivation($id)
  {
    $user = User::where('is_guest', false)->find($id);

    if (!$user) {
      return response()->json(['status' => 'error', 'message' => 'User not found'], 404);
    }

    if ($user->active) {
      return response()->json(['status' => 'error', 'message' => 'Account is already active'], 400);
    }

    AccountActivation::sendCode($user);

    return response()->json([
      'status' => 'success',
      'message' => 'Activation email sent'
    ]);
  }

  //create the first user
  public function createFirstUser(Request $request)
  {
    User::normalizeRequestEmail($request);

    $validator = Validator::make($request->all(), [
      'password' => ['required', 'confirmed', Password::min(8)],
      'email' => ['required', 'email', 'unique:users,email'],
      'name' => ['required', 'string', 'max:255'],
    ]);

    if ($validator->fails()) {
      return response()->json(
        [
          'status' => 'error',
          'message' => 'Validation failed',
          'data' => [
            'errors' => $validator->errors()

          ]
        ],
        400
      );
    }

    // The NoUsers middleware checks there are no users yet, but two requests
    // arriving together could both pass it and both make an admin. Only one
    // request at a time gets past here, and it checks again.
    $lock = \Illuminate\Support\Facades\Cache::lock('erugo-first-user-setup', 30);
    if (!$lock->get()) {
      return response()->json(['status' => 'error', 'message' => 'First user already created'], 404);
    }

    try {
      if (User::count() > 0) {
        return response()->json(['status' => 'error', 'message' => 'First user already created'], 404);
      }

      $user = User::createAccount([
        'name' => $request->name,
        'email' => strtolower(trim($request->email)),
        'password' => Hash::make($request->password),
      ], [
        'admin' => true,
        'active' => true,
        'must_change_password' => false,
      ]);

      return response()->json([
        'status' => 'success',
        'message' => 'First user created successfully',
        'data' => [
          'user' => $user
        ]
      ]);
    } catch (\Exception $e) {
      return response()->json(
        ['status' => 'error', 'message' => 'Failed to create first user'],
        500
      );
    } finally {
      $lock->release();
    }
  }
}
