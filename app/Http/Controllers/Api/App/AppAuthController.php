<?php

namespace App\Http\Controllers\Api\App;

use App\Support\AuthTokens;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\PasswordTokens;
use App\Services\AccountActivation;
use App\Services\TwoFactor;
use App\Services\AppPasskeyHandoff;
use App\Models\Setting;
use App\Models\ReverseShareInvite;
use App\Models\LiveshareInvite;
use App\Models\LiveshareMember;
use App\Models\AuthProvider;
use App\Models\AppAuthState;
use App\Models\UserAuthProvider;
use App\Support\AppCallbackScheme;
use App\Support\AppPkce;
use App\Mail\passwordResetMail;
use App\Mail\emailVerificationMail;
use App\Jobs\sendEmail;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\URL;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Validation\Rules\Password as PasswordRules;
use Carbon\Carbon;

class AppAuthController extends Controller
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
     * Login with email and password
     */
    public function login(Request $request): JsonResponse
    {
        User::normalizeRequestEmail($request);

        $validator = Validator::make($request->all(), [
            'email' => 'required|string|email',
            'password' => 'required|string',
            'device_name' => 'nullable|string|max:255',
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

        $credentials = $request->only('email', 'password');

        // Check the password without opening a session: the second factor
        // may still be needed.
        if (!Auth::validate($credentials)) {
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_INVALID_CREDENTIALS',
                'message' => 'Invalid email or password'
            ], 401);
        }

        $user = Auth::getLastAttempted();

        if (!$user->active) {
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_ACCOUNT_INACTIVE',
                'message' => 'Account is not active',
                // True when the email was never verified, which older
                // versions didn't enforce. The app can then offer to send a
                // new code (resend-verification) and take it (verify-email).
                'data' => [
                    'email_verification_required' => AccountActivation::awaitingVerification($user),
                ],
            ], 403);
        }

        return $this->respondWithTokens($user, $request->input('device_name'));
    }

    /**
     * Finish a password sign-in that answered TWO_FACTOR_REQUIRED, with a
     * code from the authenticator app or a recovery code. Passkeys aren't
     * offered here: a native app can't use the site's passkeys without
     * associated domains set up for the server.
     */
    public function twoFactor(Request $request, TwoFactor $twoFactor): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'two_factor_token' => 'required|string',
            'method' => 'required|in:totp,recovery',
            'code' => 'required|string|max:64',
            'device_name' => 'nullable|string|max:255',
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

        $result = $twoFactor->answerWithCode($request->two_factor_token, $request->input('method'), $request->code);

        return $result instanceof User
            ? $this->respondWithTokens($result, $request->input('device_name'), 'Authentication successful', TwoFactor::VIA_SECOND_FACTOR)
            : $result;
    }

    /**
     * Start answering a sign-in challenge with a passkey. The app opens the
     * returned page in a browser sheet (ASWebAuthenticationSession), which
     * sends it back to <callback_scheme>://two-factor-callback with a code
     * for twoFactorPasskeyComplete. See AppPasskeyHandoff.
     */
    public function twoFactorPasskeyInitiate(Request $request, AppPasskeyHandoff $handoff): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'two_factor_token' => 'required|string',
            'callback_scheme' => AppCallbackScheme::rules(),
            'device_name' => 'nullable|string|max:255',
            ...AppPkce::challengeRules(),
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

        // Passkeys belong to this host name, so the page has to be on it,
        // over HTTPS like the SSO callback.
        $pageUrl = 'https://' . $request->getHttpHost() . '/auth/app-passkey';

        $result = $handoff->start(
            $request->two_factor_token,
            strtolower($request->callback_scheme),
            $request->input('device_name'),
            $pageUrl,
            $request->input('code_challenge')
        );

        return $result instanceof JsonResponse
            ? $result
            : response()->json(['status' => 'success', 'data' => $result]);
    }

    /**
     * Finish a passkey sign-in: swap the code from the callback for tokens.
     */
    public function twoFactorPasskeyComplete(Request $request, AppPasskeyHandoff $handoff, TwoFactor $twoFactor): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'code' => 'required|string|max:128',
            'state' => 'required|string|size:64',
            ...AppPkce::verifierRules(),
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

        $result = $handoff->complete($request->code, $request->state, verifier: $request->input('code_verifier'));
        if (!$result) {
            return $twoFactor->challengeExpired();
        }

        [$user, $deviceName] = $result;

        return $this->respondWithTokens($user, $deviceName, 'Authentication successful', TwoFactor::VIA_SECOND_FACTOR);
    }

    /**
     * Start signing in with just a passkey, when the admin allows it. Works
     * like twoFactorPasskeyInitiate, without a password first: the page asks
     * for any passkey saved for this server and sends the browser back to
     * <callback_scheme>://passkey-callback with a code for passkeyComplete.
     */
    public function passkeyInitiate(Request $request, AppPasskeyHandoff $handoff, TwoFactor $twoFactor): JsonResponse
    {
        if (!$twoFactor->passkeyLoginEnabled()) {
            return $this->passkeyLoginOff();
        }

        $validator = Validator::make($request->all(), [
            'callback_scheme' => AppCallbackScheme::rules(),
            'device_name' => 'nullable|string|max:255',
            ...AppPkce::challengeRules(),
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

        return response()->json([
            'status' => 'success',
            'data' => $handoff->startSignIn(
                strtolower($request->callback_scheme),
                $request->input('device_name'),
                'https://' . $request->getHttpHost() . '/auth/app-passkey/sign-in',
                $request->input('code_challenge')
            ),
        ]);
    }

    /**
     * Finish a passkey-only sign-in: swap the code from the callback for
     * tokens. The account checks match a password sign-in.
     */
    public function passkeyComplete(Request $request, AppPasskeyHandoff $handoff, TwoFactor $twoFactor): JsonResponse
    {
        if (!$twoFactor->passkeyLoginEnabled()) {
            return $this->passkeyLoginOff();
        }

        $validator = Validator::make($request->all(), [
            'code' => 'required|string|max:128',
            'state' => 'required|string|size:64',
            ...AppPkce::verifierRules(),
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

        $result = $handoff->complete($request->code, $request->state, signIn: true, verifier: $request->input('code_verifier'));
        if (!$result) {
            return response()->json([
                'status' => 'error',
                'code' => 'PASSKEY_LOGIN_EXPIRED',
                'message' => 'This sign-in has expired. Please try again.',
            ], 422);
        }

        [$user, $deviceName] = $result;

        if (!$user->active) {
            $awaitingVerification = AccountActivation::awaitingVerification($user);

            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_ACCOUNT_INACTIVE',
                'message' => 'Account is not active',
                // As after a password, plus the email: the app didn't ask
                // for it, and needs it to send and check a new code.
                'data' => array_filter([
                    'email_verification_required' => $awaitingVerification,
                    'email' => $awaitingVerification ? $user->email : null,
                ], fn ($value) => $value !== null),
            ], 403);
        }

        return $this->respondWithTokens($user, $deviceName, 'Authentication successful', TwoFactor::VIA_PASSKEY);
    }

    private function passkeyLoginOff(): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'code' => 'PASSKEY_LOGIN_DISABLED',
            'message' => 'Signing in with a passkey is not turned on',
        ], 404);
    }

    /**
     * Refresh the access token using a refresh token
     */
    public function refresh(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'refresh_token' => 'required|string',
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

        $refreshToken = $request->input('refresh_token');
        
        try {
            // It must be a refresh token, so a 60-minute access token can't be
            // swapped for a 30-day refresh token.
            $user = AuthTokens::userFromRefreshToken($refreshToken);
            
            if (!$user) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'AUTH_TOKEN_INVALID',
                    'message' => 'Invalid refresh token'
                ], 401);
            }

            if (!$user->active) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'AUTH_ACCOUNT_INACTIVE',
                    'message' => 'Account is not active'
                ], 403);
            }

            // Refresh tokens are only issued once the second factor is done. An
            // SSO session stays one, so the two-factor policy leaves it alone.
            // Read before the token is invalidated, which makes it unreadable.
            $via = AuthTokens::refreshTokenIsFromSso($refreshToken) ? TwoFactor::VIA_SSO : TwoFactor::VIA_REFRESH;

            // Invalidate old token and generate new ones
            Auth::invalidate();

            return $this->respondWithTokens($user, null, 'Token refreshed', $via);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_TOKEN_INVALID',
                'message' => 'Invalid or expired refresh token'
            ], 401);
        }
    }

    /**
     * Logout and invalidate tokens
     */
    public function logout(Request $request): JsonResponse
    {
        try {
            Auth::logout();
            
            return response()->json([
                'status' => 'success',
                'message' => 'Logged out successfully'
            ]);
        } catch (\Exception $e) {
            // Even if token is invalid, return success
            return response()->json([
                'status' => 'success',
                'message' => 'Logged out successfully'
            ]);
        }
    }

    /**
     * Request a password reset email
     */
    public function forgotPassword(Request $request): JsonResponse
    {
        User::normalizeRequestEmail($request);

        $validator = Validator::make($request->all(), [
            'email' => 'required|string|email',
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

        $user = User::where('email', $request->email)->first();

        // Always return success to prevent email enumeration
        if (!$user) {
            return response()->json([
                'status' => 'success',
                'message' => 'If an account exists with this email, a password reset link has been sent'
            ]);
        }

        $token = Password::createToken($user);
        sendEmail::dispatch($user->email, passwordResetMail::class, ['token' => $token, 'user' => $user]);

        return response()->json([
            'status' => 'success',
            'message' => 'If an account exists with this email, a password reset link has been sent'
        ]);
    }

    /**
     * Reset password with token and return new auth tokens
     */
    public function resetPassword(Request $request): JsonResponse
    {
        User::normalizeRequestEmail($request);

        $validator = Validator::make($request->all(), [
            'token' => 'required|string',
            'email' => 'required|string|email',
            'password' => 'required|string|min:8|confirmed',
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

        $status = PasswordTokens::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function ($user, $password) {
                $user->forceFill([
                    'password' => Hash::make($password),
                    'remember_token' => Str::random(60),
                    'must_change_password' => false,
                    // Sign out every existing session.
                    'token_version' => (int) $user->token_version + 1,
                    // The reset link went to this address, so it's proven.
                    'email_unconfirmed' => false,
                ])->save();

                // A reset is what someone does when the account may not be
                // theirs alone any more, so API tokens go with the sessions.
                $user->tokens()->delete();

                event(new PasswordReset($user));
            }
        );

        if ($status === Password::PASSWORD_RESET) {
            $user = User::where('email', $request->email)->first();

            // The reset link only proves access to the email account, so a
            // user with 2FA still needs the second factor to sign in.
            $twoFactor = app(TwoFactor::class);
            if ($user->active && $twoFactor->isRequired($user, TwoFactor::VIA_PASSWORD)) {
                return $twoFactor->challengeResponse(
                    $user,
                    'Your password has been changed. Enter a code to finish signing in.'
                );
            }

            return $this->respondWithTokens($user);
        }

        return response()->json([
            'status' => 'error',
            'code' => 'AUTH_RESET_FAILED',
            'message' => 'Password reset failed. The token may be invalid or expired.'
        ], 400);
    }

    /**
     * Register a new user via self-registration
     */
    public function register(Request $request): JsonResponse
    {
        // Check if self-registration is enabled
        $enabled = Setting::where('key', 'self_registration_enabled')->first();
        if (!$enabled || $enabled->value !== 'true') {
            return response()->json([
                'status' => 'error',
                'code' => 'REGISTRATION_DISABLED',
                'message' => 'Self-registration is not enabled'
            ], 403);
        }

        User::normalizeRequestEmail($request);

        $validator = Validator::make($request->all(), [
            'email' => ['required', 'email', 'unique:users,email'],
            'name' => ['required', 'string', 'max:255'],
            'password' => ['required', 'confirmed', PasswordRules::min(8)],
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

        // Check domain restrictions
        $allowAnyDomain = Setting::where('key', 'self_registration_allow_any_domain')->first();
        $allowedDomains = Setting::where('key', 'self_registration_allowed_domains')->first();

        if (!$allowAnyDomain || $allowAnyDomain->value !== 'true') {
            $email = $request->email;
            $domain = strtolower(substr(strrchr($email, "@"), 1));
            
            $domains = [];
            if ($allowedDomains && !empty($allowedDomains->value)) {
                $domains = array_map('trim', array_map('strtolower', explode(',', $allowedDomains->value)));
            }

            if (empty($domains) || !in_array($domain, $domains)) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'REGISTRATION_DOMAIN_NOT_ALLOWED',
                    'message' => 'Registration is not allowed for this email domain'
                ], 403);
            }
        }

        // Generate 6-digit verification code
        $code = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $expiresAt = Carbon::now()->addMinutes(15);

        try {
            $user = User::createAccount([
                'email' => $request->email,
                'name' => $request->name,
                'password' => Hash::make($request->password),
            ], [
                'admin' => false,
                'active' => false,
                'must_change_password' => false,
                'email_verification_code' => $code,
                'email_verification_code_expires_at' => $expiresAt,
            ]);

            // Pending reverse-share invites for this address move to the
            // account once the email is verified, not before.

            // Send verification email
            sendEmail::dispatch($user->email, emailVerificationMail::class, ['code' => $code, 'user' => $user]);

            return response()->json([
                'status' => 'success',
                'message' => 'Registration successful. Please check your email for the verification code.',
                'data' => [
                    'email' => $user->email
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'code' => 'REGISTRATION_FAILED',
                'message' => 'Failed to create account'
            ], 500);
        }
    }

    /**
     * Verify email with the 6-digit code and return auth tokens
     */
    public function verifyEmail(Request $request): JsonResponse
    {
        User::normalizeRequestEmail($request);

        $validator = Validator::make($request->all(), [
            'email' => ['required', 'email'],
            'code' => ['required', 'string', 'size:6'],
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

        $user = User::where('email', $request->email)->first();

        if (!$user) {
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_VERIFICATION_FAILED',
                'message' => 'Invalid email or verification code'
            ], 400);
        }

        if ($user->active) {
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_ALREADY_VERIFIED',
                'message' => 'Account is already verified'
            ], 400);
        }

        if ($user->email_verification_code !== $request->code) {
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_VERIFICATION_FAILED',
                'message' => 'Invalid email or verification code'
            ], 400);
        }

        if (Carbon::now()->isAfter($user->email_verification_code_expires_at)) {
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_VERIFICATION_EXPIRED',
                'message' => 'Verification code has expired. Please request a new one.'
            ], 400);
        }

        // Activate the account
        $user->active = true;
        $user->email_verification_code = null;
        $user->email_verification_code_expires_at = null;
        $user->email_verified_at = Carbon::now();
        $user->save();

        \App\Services\InviteTransfer::toUser($user);

        // Return tokens so the user is logged in after verification
        return $this->respondWithTokens($user);
    }

    /**
     * Resend verification code
     */
    public function resendVerification(Request $request): JsonResponse
    {
        User::normalizeRequestEmail($request);

        $validator = Validator::make($request->all(), [
            'email' => ['required', 'email'],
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

        $user = User::where('email', $request->email)->first();

        // Always return success to prevent email enumeration
        if (!$user || $user->active) {
            return response()->json([
                'status' => 'success',
                'message' => 'If an unverified account exists with this email, a new verification code has been sent.'
            ]);
        }

        // Generate new code
        $code = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $expiresAt = Carbon::now()->addMinutes(15);

        $user->email_verification_code = $code;
        $user->email_verification_code_expires_at = $expiresAt;
        $user->save();

        sendEmail::dispatch($user->email, emailVerificationMail::class, ['code' => $code, 'user' => $user]);

        return response()->json([
            'status' => 'success',
            'message' => 'If an unverified account exists with this email, a new verification code has been sent.'
        ]);
    }

    /**
     * Register a new user via a liveshare invite token.
     * Returns tokens in JSON body (app-style auth).
     */
    public function registerViaInvite(Request $request, string $token): JsonResponse
    {
        $invite = LiveshareInvite::where('token', $token)
            ->with('liveshare')
            ->first();

        if (!$invite) {
            return response()->json([
                'status' => 'error',
                'code' => 'LIVESHARE_INVITE_NOT_FOUND',
                'message' => 'Invite not found'
            ], 404);
        }

        if (!$invite->canBeUsed()) {
            $code = $invite->isExpired() ? 'LIVESHARE_INVITE_EXPIRED' : 'LIVESHARE_INVITE_EXHAUSTED';
            $message = $invite->isExpired() ? 'This invite has expired' : 'This invite has been used up';

            return response()->json([
                'status' => 'error',
                'code' => $code,
                'message' => $message
            ], 410);
        }

        User::normalizeRequestEmail($request);

        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'unique:users,email'],
            'password' => ['required', 'confirmed', PasswordRules::min(8)],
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

        // For email invites, verify the email matches
        if ($invite->type === 'email' && !$invite->isValidForEmail($request->email)) {
            return response()->json([
                'status' => 'error',
                'code' => 'LIVESHARE_INVITE_EMAIL_MISMATCH',
                'message' => 'This invite was sent to a different email address'
            ], 403);
        }

        // Determine if user should be restricted based on self-registration setting
        $selfRegEnabled = Setting::where('key', 'self_registration_enabled')->first();
        $isRestricted = !($selfRegEnabled && $selfRegEnabled->value === 'true');

        $user = User::createAccount([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
        ], [
            'admin' => false,
            'active' => true,
            'must_change_password' => false,
            'is_restricted' => $isRestricted,
        ]);

        // Add user as a member of the liveshare
        LiveshareMember::create([
            'liveshare_id' => $invite->liveshare->id,
            'user_id' => $user->id,
            'role' => $invite->role,
        ]);

        $invite->recordUse();

        // Generate tokens (app-style: both in response body)
        $accessToken = Auth::login($user);

        if (!$accessToken) {
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_TOKEN_GENERATION_FAILED',
                'message' => 'Failed to generate access token'
            ], 500);
        }

        $refreshToken = AuthTokens::issueRefreshToken($user, $this->getRefreshTokenTTL());

        return response()->json([
            'status' => 'success',
            'message' => 'Registration successful',
            'data' => [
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
                    'must_change_password' => (bool) $user->must_change_password,
                ],
                'liveshare_long_id' => $invite->liveshare->long_id,
            ]
        ]);
    }

    /**
     * Get self-registration settings
     */
    public function registrationSettings(): JsonResponse
    {
        $enabled = Setting::where('key', 'self_registration_enabled')->first();
        $allowAnyDomain = Setting::where('key', 'self_registration_allow_any_domain')->first();
        $allowedDomains = Setting::where('key', 'self_registration_allowed_domains')->first();
        
        // Parse allowed domains from comma-separated string
        $domains = [];
        if ($allowedDomains && !empty($allowedDomains->value)) {
            $domains = array_map('trim', explode(',', $allowedDomains->value));
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'self_registration_enabled' => $enabled ? $enabled->value === 'true' : false,
                'allowed_domains' => $domains,
                'allow_any_domain' => $allowAnyDomain ? $allowAnyDomain->value === 'true' : false,
            ]
        ]);
    }

    /**
     * Respond with access and refresh tokens in body (for native apps)
     */
    private function respondWithTokens(
        User $user,
        ?string $deviceName = null,
        string $message = 'Authentication successful',
        string $via = TwoFactor::VIA_PASSWORD
    ): JsonResponse {
        // Every path that hands out tokens comes through here, including
        // password reset and linking an SSO provider, so check once more.
        if (!$user->active) {
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_ACCOUNT_INACTIVE',
                'message' => 'Account is not active'
            ], 403);
        }

        // Each caller says how the session is being opened. Anything that
        // doesn't say counts as a password sign-in and needs the second
        // factor if the user has one.
        $twoFactor = app(TwoFactor::class);
        if ($twoFactor->isRequired($user, $via)) {
            return $twoFactor->challengeResponse($user);
        }
        // The app can't add a second factor, so someone the admin requires
        // to have one is sent to the web. A refresh gets 401 so the app
        // signs out, and the next sign-in shows this message.
        if ($twoFactor->needsSetup($user, $via)) {
            return $twoFactor->setupOnWebResponse($via === TwoFactor::VIA_REFRESH ? 401 : 403);
        }

        $accessToken = Auth::login($user);

        if (!$accessToken) {
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_TOKEN_GENERATION_FAILED',
                'message' => 'Failed to generate access token'
            ], 500);
        }

        // Generate refresh token with 30-day TTL
        $refreshToken = AuthTokens::issueRefreshToken($user, $this->getRefreshTokenTTL(), $via === TwoFactor::VIA_SSO);

        return response()->json([
            'status' => 'success',
            'message' => $message,
            'data' => [
                'access_token' => $accessToken,
                'refresh_token' => $refreshToken,
                'token_type' => 'Bearer',
                'access_token_expires_in' => $this->getAccessTokenTTL() * 60, // seconds
                'refresh_token_expires_in' => $this->getRefreshTokenTTL() * 60, // seconds
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'admin' => (bool) $user->admin,
                    'is_guest' => (bool) $user->is_guest,
                    'must_change_password' => (bool) $user->must_change_password,
                ]
            ]
        ]);
    }

    /**
     * Initiate external OAuth flow for native apps
     * 
     * Generates a state token and returns the authorization URL for the provider.
     * The app should open this URL in a browser/webview.
     */
    public function externalInitiate(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'provider_id' => 'required|integer',
            'callback_scheme' => AppCallbackScheme::rules(),
            'device_name' => 'nullable|string|max:255',
            ...AppPkce::challengeRules(),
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

        $provider = AuthProvider::where('id', $request->provider_id)
            ->where('enabled', true)
            ->first();

        if (!$provider) {
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_PROVIDER_NOT_FOUND',
                'message' => 'Authentication provider not found or not enabled'
            ], 404);
        }

        // Clean up expired states
        AppAuthState::cleanupExpired();

        // Generate cryptographic state token
        $state = Str::random(64);
        $expiresAt = Carbon::now()->addMinutes(10);

        // Store the state
        AppAuthState::create([
            'state' => $state,
            'provider_id' => $provider->id,
            'callback_scheme' => $request->callback_scheme,
            'device_name' => $request->device_name,
            'action' => 'login',
            'expires_at' => $expiresAt,
            'code_challenge' => $request->input('code_challenge'),
        ]);

        // Build authorization URL using the provider class
        $providerClass = $this->getProviderClass($provider->provider_class);
        $providerInstance = new $providerClass($provider);
        
        // Get the redirect URL with the state parameter
        // We use the same callback URL as the web flow - the state parameter 
        // will be used to identify this as an app flow and redirect accordingly
        // Force HTTPS for the callback URL as OAuth providers require exact URL matching
        URL::forceScheme('https');
        $callbackUrl = route('social.provider.callback', ['provider' => $provider->uuid]);
        $authorizationUrl = $providerInstance->getAuthorizationUrl($state, $callbackUrl);

        return response()->json([
            'status' => 'success',
            'data' => [
                'authorization_url' => $authorizationUrl,
                'state' => $state,
                'expires_in' => 600, // 10 minutes in seconds
            ]
        ]);
    }

    /**
     * Complete external OAuth flow for native apps
     * 
     * Exchanges the authorization code for tokens and creates/finds user.
     */
    public function externalComplete(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'code' => 'required|string',
            'state' => 'required|string|size:64',
            ...AppPkce::verifierRules(),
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

        // Look up the state
        $authState = AppAuthState::where('state', $request->state)->first();

        if (!$authState) {
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_STATE_INVALID',
                'message' => 'Invalid or expired state token'
            ], 400);
        }

        if ($authState->isExpired()) {
            $authState->delete();
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_STATE_EXPIRED',
                'message' => 'State token has expired'
            ], 400);
        }

        // The code is the one the callback gave the app for this state, not
        // the provider's (see ExternalAuthController::redirectToApp). It
        // can't be guessed, so a wrong one is refused without ending the
        // sign-in (that would let anyone who saw the state cancel it). A
        // wrong verifier ends it: only a caught link gets that far.
        if ($authState->app_code_hash === null || !hash_equals($authState->app_code_hash, hash('sha256', $request->code))) {
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_CODE_INVALID',
                'message' => 'This code does not belong to this sign-in',
            ], 400);
        }

        if (!AppPkce::matches($authState->code_challenge, $request->input('code_verifier'))) {
            $authState->delete();
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_PKCE_INVALID',
                'message' => 'The code verifier does not match this sign-in',
            ], 400);
        }

        // Claim the sign-in in one statement before the provider sees the
        // code, so two requests at once can't both finish it.
        $claimed = AppAuthState::whereKey($authState->getKey())
            ->where('app_code_hash', $authState->app_code_hash)
            ->delete();
        if ($claimed !== 1) {
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_STATE_INVALID',
                'message' => 'Invalid or expired state token',
            ], 400);
        }

        $provider = $authState->provider;
        if (!$provider || !$provider->enabled) {
            $authState->delete();
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_PROVIDER_NOT_FOUND',
                'message' => 'Authentication provider not found or not enabled'
            ], 404);
        }

        try {
            // Exchange code for user info using the provider class
            $providerClass = $this->getProviderClass($provider->provider_class);
            $providerInstance = new $providerClass($provider);
            
            // Use the same callback URL that was used in the authorization request
            // Force HTTPS to match the URL used in the authorization request
            URL::forceScheme('https');
            $callbackUrl = route('social.provider.callback', ['provider' => $provider->uuid]);
            $authProviderUser = $providerInstance->exchangeCodeForUser($authState->provider_code, $callbackUrl);

            // Handle account linking if this was a link action
            if ($authState->action === 'link' && $authState->user_id) {
                $user = User::find($authState->user_id);
                if (!$user) {
                    $authState->delete();
                    return response()->json([
                        'status' => 'error',
                        'code' => 'AUTH_USER_NOT_FOUND',
                        'message' => 'User not found'
                    ], 404);
                }

                // Link the provider to the user
                $this->linkProviderToUser($user, $provider, $authProviderUser);
                $authState->delete();

                return $this->respondWithTokens($user, $authState->device_name, 'Authentication successful', TwoFactor::VIA_SSO);
            }

            // Normal login flow
            // Check if the provider is linked to any user
            $linkedAuth = UserAuthProvider::where('auth_provider_id', $provider->id)
                ->where('provider_user_id', $authProviderUser->sub)
                ->first();

            if ($linkedAuth) {
                $user = User::find($linkedAuth->user_id);
                if (!$user) {
                    $authState->delete();
                    return response()->json([
                        'status' => 'error',
                        'code' => 'AUTH_USER_NOT_FOUND',
                        'message' => 'User not found'
                    ], 404);
                }

                if (!$user->active) {
                    $authState->delete();
                    return response()->json([
                        'status' => 'error',
                        'code' => 'AUTH_ACCOUNT_INACTIVE',
                        'message' => 'Account is not active'
                    ], 403);
                }

                $authState->delete();
                return $this->respondWithTokens($user, $authState->device_name, 'Authentication successful', TwoFactor::VIA_SSO);
            }

            // No linked account found, try to find a user with the same email
            $user = null;

            // Only match on email when the provider says it verified it.
            if ($provider->trust_email && $authProviderUser->hasVerifiedEmail()) {
                // Skip accounts whose owner changed the email themselves and
                // hasn't proven it yet.
                $user = User::where('email', User::normalizeEmail($authProviderUser->email))
                    ->where('email_unconfirmed', false)
                    ->first();
            }

            // If no user found and allow_registration is enabled, create a new user
            if (!$user && $provider->allow_registration) {
                // Check if email is already taken
                $existingUser = User::where('email', User::normalizeEmail($authProviderUser->email))->first();
                if ($existingUser) {
                    $authState->delete();
                    return response()->json([
                        'status' => 'error',
                        'code' => 'AUTH_EMAIL_EXISTS',
                        'message' => 'An account with this email already exists. Please link your account to this provider from your profile settings.'
                    ], 409);
                }
                
                $user = $this->createUserFromProvider($authProviderUser);
            }

            if (!$user) {
                $authState->delete();
                return response()->json([
                    'status' => 'error',
                    'code' => 'AUTH_ACCOUNT_NOT_FOUND',
                    'message' => 'Account not found. Please check that you have linked your account to this provider.'
                ], 404);
            }

            if (!$user->active) {
                $authState->delete();
                return response()->json([
                    'status' => 'error',
                    'code' => 'AUTH_ACCOUNT_INACTIVE',
                    'message' => 'Account is not active'
                ], 403);
            }

            // Link the provider to the user
            $this->linkProviderToUser($user, $provider, $authProviderUser);
            $authState->delete();

            return $this->respondWithTokens($user, $authState->device_name, 'Authentication successful', TwoFactor::VIA_SSO);
        } catch (\Exception $e) {
            $authState->delete();
            \Log::error('External auth complete failed: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_EXTERNAL_FAILED',
                'message' => 'External authentication failed'
            ], 500);
        }
    }

    /**
     * Initiate external OAuth flow to link a provider to an existing account
     * 
     * Requires authentication. Similar to externalInitiate but marks the state for linking.
     */
    public function externalLink(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'provider_id' => 'required|integer',
            'callback_scheme' => AppCallbackScheme::rules(),
            ...AppPkce::challengeRules(),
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

        $provider = AuthProvider::where('id', $request->provider_id)
            ->where('enabled', true)
            ->first();

        if (!$provider) {
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_PROVIDER_NOT_FOUND',
                'message' => 'Authentication provider not found or not enabled'
            ], 404);
        }

        // Check if provider is already linked
        $existingLink = $user->authProviders()->where('auth_provider_id', $provider->id)->first();
        if ($existingLink) {
            return response()->json([
                'status' => 'error',
                'code' => 'AUTH_PROVIDER_ALREADY_LINKED',
                'message' => 'This provider is already linked to your account'
            ], 409);
        }

        // Clean up expired states
        AppAuthState::cleanupExpired();

        // Generate cryptographic state token
        $state = Str::random(64);
        $expiresAt = Carbon::now()->addMinutes(10);

        // Store the state with user_id for linking
        AppAuthState::create([
            'state' => $state,
            'provider_id' => $provider->id,
            'callback_scheme' => $request->callback_scheme,
            'action' => 'link',
            'user_id' => $user->id,
            'expires_at' => $expiresAt,
            'code_challenge' => $request->input('code_challenge'),
        ]);

        // Build authorization URL using the provider class
        $providerClass = $this->getProviderClass($provider->provider_class);
        $providerInstance = new $providerClass($provider);
        
        // Use the same callback URL as the web flow - the state parameter 
        // will be used to identify this as an app flow and redirect accordingly
        // Force HTTPS for the callback URL as OAuth providers require exact URL matching
        URL::forceScheme('https');
        $callbackUrl = route('social.provider.callback', ['provider' => $provider->uuid]);
        $authorizationUrl = $providerInstance->getAuthorizationUrl($state, $callbackUrl);

        return response()->json([
            'status' => 'success',
            'data' => [
                'authorization_url' => $authorizationUrl,
                'state' => $state,
                'expires_in' => 600,
            ]
        ]);
    }

    /**
     * Get the fully qualified class name for an auth provider
     */
    private function getProviderClass(string $class): string
    {
        return "App\\AuthProviders\\" . $class . "AuthProvider";
    }

    /**
     * Create a new user from auth provider data
     */
    private function createUserFromProvider($authProviderUser): User
    {
        $user = User::createAccount([
            'name' => $authProviderUser->name,
            'email' => User::normalizeEmail($authProviderUser->email),
            'password' => bcrypt(bin2hex(random_bytes(32))),
        ], [
            'admin' => false,
            'active' => true,
            'must_change_password' => false,
            'is_guest' => false,
            'password_set' => false,
        ]);

        // Only take over invites sent to this address if the provider says
        // it verified the email.
        if ($authProviderUser->hasVerifiedEmail()) {
            \App\Services\InviteTransfer::toUser($user);
        }

        return $user;
    }

    /**
     * Link a provider to a user
     */
    private function linkProviderToUser(User $user, AuthProvider $provider, $authProviderUser): void
    {
        $user->authProviders()->syncWithoutDetaching([
            $provider->id => [
                'provider_user_id' => $authProviderUser->sub,
                'provider_email' => $authProviderUser->email,
                'provider_data' => json_encode([
                    'name' => $authProviderUser->name,
                    'avatar' => $authProviderUser->avatar ?? null,
                ])
            ]
        ]);
    }
}
