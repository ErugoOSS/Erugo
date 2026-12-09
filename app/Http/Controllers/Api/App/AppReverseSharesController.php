<?php

namespace App\Http\Controllers\Api\App;

use App\Support\AuthTokens;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\ReverseShareInvite;
use App\Support\ReverseShareInviteToken;
use App\Models\Setting;
use App\Mail\reverseShareInviteMail;
use App\Jobs\sendEmail;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

class AppReverseSharesController extends Controller
{
    /**
     * Access token TTL in minutes. Read from config rather than the JWT
     * factory, because issuing the refresh token calls Auth::setTTL() and
     * changes the factory's TTL for the rest of the request.
     */
    private function getAccessTokenTTL(): int
    {
        return (int) config('jwt.ttl');
    }

    /**
     * Refresh token TTL in minutes (30 days for apps)
     */
    private function getRefreshTokenTTL(): int
    {
        return (int) config('jwt.refresh_token_ttl.app');
    }

    /**
     * Create a reverse share invite (authenticated)
     * 
     * Request body:
     * - recipient_name: string (required) - Name of the recipient
     * - recipient_email: string (required) - Email of the recipient
     * - message: string (optional) - Message to include in the invite
     */
    public function invite(Request $request): JsonResponse
    {
        // Guests and restricted accounts can't send invites of their own.
        $user = Auth::user();
        if (!$user || $user->is_guest || $user->isRestricted()) {
            return response()->json([
                'status' => 'error',
                'code' => 'INVITE_NOT_ALLOWED',
                'message' => 'You cannot send reverse share invites'
            ], 403);
        }
        $allowReverseShares = Setting::where('key', 'allow_reverse_shares')->first()?->value;
        $allowReverseShares = filter_var($allowReverseShares, FILTER_VALIDATE_BOOLEAN);

        if (!$allowReverseShares) {
            return response()->json([
                'status' => 'error',
                'code' => 'REVERSE_SHARES_DISABLED',
                'message' => 'Reverse shares are not allowed'
            ], 400);
        }

        User::normalizeRequestEmail($request, 'recipient_email');

        $validator = Validator::make($request->all(), [
            'recipient_name' => ['required', 'string', 'max:255'],
            'recipient_email' => ['required', 'email', 'max:255'],
            'message' => ['nullable', 'string', 'max:1000'],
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

        $user = Auth::user();

        if (!$user) {
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_UNAUTHORIZED',
                'message' => 'Unauthorized'
            ], 401);
        }

        // Check if recipient is an existing non-guest user
        $existingUser = User::where('email', $request->recipient_email)
            ->where(function ($query) {
                $query->where('is_guest', false)
                    ->orWhereNull('is_guest');
            })
            ->first();

        $encryptedToken = null;
        $expiresAt = now()->addDays(7);
        $guestUserId = null;

        if ($existingUser) {
            // Existing user - no token, no guest user
            // They will need to log in with their credentials
            $guestUserId = null;
        } else {
            // Create a guest user for the invite
            $guestUser = User::createAccount([
                'name' => $request->recipient_name,
                'email' => Str::random(20), // Random email for the guest user
                'password' => Hash::make(Str::random(20)), // Random password
            ], [
                'is_guest' => true,
                'password_set' => false,
            ]);
            $guestUserId = $guestUser->id;

            // Generate a token only for guest users
            $encryptedToken = ReverseShareInviteToken::issue($guestUser, $expiresAt);
        }

        $invite = ReverseShareInvite::create([
            'user_id' => $user->id,
            'guest_user_id' => $guestUserId,
            'recipient_name' => $request->recipient_name,
            'recipient_email' => $request->recipient_email,
            'message' => $request->message,
            'expires_at' => $expiresAt
        ]);

        sendEmail::dispatch($request->recipient_email, reverseShareInviteMail::class, [
            'user' => $user,
            'invite' => $invite,
            'token' => $encryptedToken,
            'isExistingUser' => $existingUser !== null
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Invite sent successfully',
            'data' => [
                'invite' => $this->formatInvite($invite),
                'is_existing_user' => $existingUser !== null
            ]
        ]);
    }

    /**
     * Accept a reverse share invite with token (guest flow)
     * This is for guests who received an invite email with a token
     * 
     * Request body:
     * - token: string (required) - The encrypted token from the invite email
     * - device_name: string (optional) - Device name for the token
     */
    public function accept(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'token' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:255'],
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

        try {
            $token = Crypt::decryptString($request->token);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'code' => 'INVALID_TOKEN',
                'message' => 'Invalid or expired token'
            ], 401);
        }

        $user = Auth::setToken($token)->user();

        if (!$user) {
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_UNAUTHORIZED',
                'message' => 'Invalid or expired token'
            ], 401);
        }

        $invite = ReverseShareInvite::where('guest_user_id', $user->id)->first();

        if (!$invite) {
            return response()->json([
                'status' => 'error',
                'code' => 'INVITE_NOT_FOUND',
                'message' => 'Invite not found'
            ], 404);
        }

        // A withdrawn invite answers like an expired one.
        if ($invite->isExpired() || $invite->isRevoked()) {
            return response()->json([
                'status' => 'error',
                'code' => 'INVITE_EXPIRED',
                'message' => 'Invite has expired'
            ], 410);
        }

        if ($invite->isFinished()) {
            return response()->json([
                'status' => 'error',
                'code' => 'INVITE_ALREADY_USED',
                'message' => 'Invite has already been used'
            ], 410);
        }

        // The invite and the emailed token stay valid until the guest's upload
        // creates a share, so a failed or abandoned upload can be retried.

        // Return new tokens for the guest user
        return $this->respondWithTokens($user, $request->device_name, $invite);
    }

    /**
     * Accept a reverse share invite by ID (authenticated user flow)
     * This is for existing users who must log in first
     * 
     * Request body:
     * - invite_id: integer (required) - The ID of the invite to accept
     */
    public function acceptById(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'invite_id' => ['required', 'integer'],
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

        $user = Auth::user();

        if (!$user) {
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_UNAUTHORIZED',
                'message' => 'Unauthorized'
            ], 401);
        }

        $invite = ReverseShareInvite::find($request->invite_id);

        if (!$invite) {
            return response()->json([
                'status' => 'error',
                'code' => 'INVITE_NOT_FOUND',
                'message' => 'Invite not found'
            ], 404);
        }

        // Verify the logged-in user's email matches the invite's recipient_email
        if (strtolower($user->email) !== strtolower($invite->recipient_email)) {
            return response()->json([
                'status' => 'error',
                'code' => 'INVITE_EMAIL_MISMATCH',
                'message' => 'This invite was sent to a different email address'
            ], 403);
        }

        // Anyone can type a new email into their profile, so a changed email
        // only counts once a password reset link sent to it has been used.
        if ($user->email_unconfirmed) {
            return response()->json([
                'status' => 'error',
                'code' => 'EMAIL_UNCONFIRMED',
                'message' => 'Please confirm your email address first: use "Forgot password" to send a reset link to it.'
            ], 403);
        }

        // A withdrawn invite answers like an expired one.
        if ($invite->isExpired() || $invite->isRevoked()) {
            return response()->json([
                'status' => 'error',
                'code' => 'INVITE_EXPIRED',
                'message' => 'Invite has expired'
            ], 410);
        }

        if ($invite->isFinished()) {
            return response()->json([
                'status' => 'error',
                'code' => 'INVITE_ALREADY_USED',
                'message' => 'Invite has already been used'
            ], 410);
        }

        // Store the active invite ID on the user for the upload process to reference
        $invite->guest_user_id = $user->id;
        $invite->markAsUsed();

        return response()->json([
            'status' => 'success',
            'message' => 'Invite accepted. You can now upload files.',
            'data' => [
                'invite' => $this->formatInvite($invite)
            ]
        ]);
    }

    /**
     * Generate tokens and return response for App API
     */
    private function respondWithTokens(User $user, ?string $deviceName = null, ?ReverseShareInvite $invite = null): JsonResponse
    {
        $accessToken = Auth::login($user);

        if (!$accessToken) {
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_TOKEN_GENERATION_FAILED',
                'message' => 'Failed to generate access token'
            ], 500);
        }

        // Generate refresh token with 30-day TTL
        $refreshToken = AuthTokens::issueRefreshToken($user, $this->getRefreshTokenTTL());

        $data = [
            'access_token' => $accessToken,
            'refresh_token' => $refreshToken,
            'token_type' => 'Bearer',
            'access_token_expires_in' => $this->getAccessTokenTTL() * 60,
            'refresh_token_expires_in' => $this->getRefreshTokenTTL() * 60,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'admin' => (bool) $user->admin,
                'is_guest' => (bool) $user->is_guest,
            ],
        ];

        if ($invite) {
            $data['invite'] = $this->formatInvite($invite);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Invite accepted successfully',
            'data' => $data
        ]);
    }

    /**
     * Format invite for response
     */
    private function formatInvite(ReverseShareInvite $invite): array
    {
        return [
            'id' => $invite->id,
            'recipient_name' => $invite->recipient_name,
            'recipient_email' => $invite->recipient_email,
            'message' => $invite->message,
            'expires_at' => $invite->expires_at,
            'used_at' => $invite->used_at,
            'completed_at' => $invite->completed_at,
            'created_at' => $invite->created_at,
        ];
    }
}
