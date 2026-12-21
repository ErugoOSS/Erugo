<?php

namespace App\Http\Controllers;

use App\Support\AuthTokens;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

use App\Models\User;
use App\Services\PasswordTokens;
use App\Models\LiveshareInvite;
use App\Models\LiveshareMember;
use App\Models\Setting;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password as PasswordRule;
use App\Mail\passwordResetMail;
use App\Jobs\sendEmail;
use App\Services\AccountActivation;
use Illuminate\Auth\Events\PasswordReset;
use App\Models\ReverseShareInvite;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Contracts\Encryption\DecryptException;
use App\Services\TwoFactor;
use App\Services\Passkeys;
use App\Services\AppPasskeyHandoff;


class AuthController extends Controller
{

    public function login(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|string|email',
            'password' => 'required|string',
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

        $credentials = $request->only('email', 'password');
        $credentials['email'] = strtolower(trim($credentials['email']));

        // Check the password without opening a session: the second factor
        // may still be needed.
        if (!Auth::validate($credentials)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized'
            ], 401);
        }

        $user = Auth::getLastAttempted();

        if (!$user->active) {
            // The password was right but the email was never verified, which
            // older versions didn't enforce. Tell the login page so it can show
            // the code screen, where a new code can be sent.
            if (AccountActivation::awaitingVerification($user)) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'EMAIL_NOT_VERIFIED',
                    'message' => 'Account is not active'
                ], 403);
            }

            return response()->json([
                'status' => 'error',
                'message' => 'Account is not active'
            ], 403);
        }

        return $this->respondWithToken($user, TwoFactor::VIA_PASSWORD);
    }

    /**
     * Finish a password sign-in with a code from the authenticator app or a
     * recovery code.
     */
    public function twoFactorLogin(Request $request, TwoFactor $twoFactor)
    {
        $request->validate([
            'two_factor_token' => 'required|string',
            'method' => 'required|in:totp,recovery',
            'code' => 'required|string|max:64',
        ]);

        $result = $twoFactor->answerWithCode($request->two_factor_token, $request->input('method'), $request->code);

        return $result instanceof User ? $this->respondWithToken($result, TwoFactor::VIA_SECOND_FACTOR) : $result;
    }

    public function twoFactorPasskeyOptions(Request $request, TwoFactor $twoFactor, Passkeys $passkeys)
    {
        $request->validate(['two_factor_token' => 'required|string']);

        return $twoFactor->passkeyOptions($request->two_factor_token, $passkeys);
    }

    public function twoFactorPasskeyLogin(Request $request, TwoFactor $twoFactor, Passkeys $passkeys)
    {
        $request->validate([
            'two_factor_token' => 'required|string',
            'credential' => 'required|array',
        ]);

        $result = $twoFactor->answerWithPasskey($request->two_factor_token, $request->input('credential'), $passkeys);

        return $result instanceof User ? $this->respondWithToken($result, TwoFactor::VIA_SECOND_FACTOR) : $result;
    }

    // ----- the mobile app's passkey page --------------------------------------
    //
    // The app can't use the server's passkeys itself, so it opens
    // /auth/app-passkey in a browser sheet. These two endpoints run the
    // passkey check for that page. See AppPasskeyHandoff.

    public function appPasskeyOptions(Request $request, AppPasskeyHandoff $handoff, Passkeys $passkeys)
    {
        $request->validate(['state' => 'required|string|size:64']);

        return $handoff->options($request->state, $passkeys);
    }

    public function appPasskeyAnswer(Request $request, AppPasskeyHandoff $handoff, Passkeys $passkeys)
    {
        $request->validate([
            'state' => 'required|string|size:64',
            'credential' => 'required|array',
        ]);

        return $handoff->answer($request->state, $request->input('credential'), $passkeys);
    }

    // ----- first-time setup when the admin policy requires two-factor -------
    //
    // A user who must have two-factor but has none gets a setup token after
    // the password instead of a session. These four endpoints are all it
    // works for. They don't ask for the password again: it was just checked.

    public function twoFactorSetupTotp(Request $request, TwoFactor $twoFactor)
    {
        $request->validate(['setup_token' => 'required|string']);

        $user = $twoFactor->userForSetupToken($request->setup_token);
        if (!$user) {
            return $twoFactor->setupExpired();
        }

        return response()->json([
            'status' => 'success',
            'data' => $twoFactor->startTotp($user),
        ]);
    }

    public function twoFactorSetupTotpConfirm(Request $request, TwoFactor $twoFactor)
    {
        $request->validate([
            'setup_token' => 'required|string',
            'code' => 'required|string|max:16',
        ]);

        $user = $twoFactor->userForSetupToken($request->setup_token);
        if (!$user) {
            return $twoFactor->setupExpired();
        }

        return $this->finishTwoFactorSetup($request->setup_token, $user, $twoFactor->confirmTotp($user, $request->code));
    }

    public function twoFactorSetupPasskeyOptions(Request $request, TwoFactor $twoFactor, Passkeys $passkeys)
    {
        $request->validate(['setup_token' => 'required|string']);

        $user = $twoFactor->userForSetupToken($request->setup_token);
        if (!$user) {
            return $twoFactor->setupExpired();
        }

        return response()->json([
            'status' => 'success',
            'data' => ['options' => $passkeys->registrationOptions($user)],
        ]);
    }

    public function twoFactorSetupPasskey(Request $request, TwoFactor $twoFactor, Passkeys $passkeys)
    {
        $request->validate([
            'setup_token' => 'required|string',
            'name' => 'nullable|string|max:100',
            'credential' => 'required|array',
        ]);

        $user = $twoFactor->userForSetupToken($request->setup_token);
        if (!$user) {
            return $twoFactor->setupExpired();
        }

        $result = $twoFactor->addPasskey($user, $request->input('credential'), (string) $request->input('name', ''), $passkeys);

        return $this->finishTwoFactorSetup($request->setup_token, $user, $result);
    }

    /**
     * Once the first factor is saved, open the session and hand over the
     * recovery codes, which are shown once.
     */
    private function finishTwoFactorSetup(string $token, User $user, array|JsonResponse $result)
    {
        if ($result instanceof JsonResponse) {
            return $result;
        }

        app(TwoFactor::class)->completeSetup($token);

        $response = $this->respondWithToken($user->fresh(), TwoFactor::VIA_SECOND_FACTOR);
        $data = $response->getData(true);
        $data['data']['recovery_codes'] = $result['recovery_codes'];

        return $response->setData($data);
    }

    // ----- signing in with just a passkey ------------------------------------
    //
    // Only when an admin has turned on passkey_login_enabled. The passkey is
    // checked with user verification, so it stands in for both the password
    // and the second step.

    public function passkeyLoginOptions(Passkeys $passkeys)
    {
        if (!app(TwoFactor::class)->passkeyLoginEnabled()) {
            return $this->passkeyLoginOff();
        }

        $token = Str::random(64);

        return response()->json([
            'status' => 'success',
            'data' => [
                'token' => $token,
                'options' => $passkeys->discoverableOptions($token),
            ],
        ]);
    }

    public function passkeyLogin(Request $request, Passkeys $passkeys)
    {
        if (!app(TwoFactor::class)->passkeyLoginEnabled()) {
            return $this->passkeyLoginOff();
        }

        $request->validate([
            'token' => 'required|string',
            'credential' => 'required|array',
        ]);

        // Unknown passkey, wrong account or a failed check all get the same
        // answer. Guests have no passkeys, but are turned away here as well.
        $user = $passkeys->verifyDiscoverable($request->token, $request->input('credential'));
        if (!$user || $user->is_guest) {
            return response()->json([
                'status' => 'error',
                'code' => 'PASSKEY_LOGIN_FAILED',
                'message' => 'This passkey could not be used to sign in',
            ], 401);
        }

        // The same checks as a password sign-in. The passkey has proved who
        // this is, so the email can go back for the code screen.
        if (!$user->active) {
            if (AccountActivation::awaitingVerification($user)) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'EMAIL_NOT_VERIFIED',
                    'message' => 'Account is not active',
                    'data' => ['email' => $user->email],
                ], 403);
            }

            return response()->json([
                'status' => 'error',
                'code' => 'ACCOUNT_NOT_ACTIVE',
                'message' => 'Account is not active'
            ], 403);
        }

        return $this->respondWithToken($user, TwoFactor::VIA_PASSKEY);
    }

    private function passkeyLoginOff()
    {
        return response()->json([
            'status' => 'error',
            'code' => 'PASSKEY_LOGIN_DISABLED',
            'message' => 'Signing in with a passkey is not turned on',
        ], 404);
    }

    //refresh the token
    public function refresh()
    {
        //grab the token from refresh_token cookie
        $refreshToken = request()->cookie('refresh_token');
        if (!$refreshToken) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized'
            ], 401);
        }

        //get the user from the token. It must be a refresh token, so a
        //60-minute access token can't be swapped for a long-lived one.
        $user = AuthTokens::userFromRefreshToken($refreshToken);

        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized'
            ], 401);
        }

        if (!$user->active) {
            return response()->json([
                'status' => 'error',
                'message' => 'Account is not active'
            ], 403);
        }

        // Refresh tokens are only issued once the second factor is done. An
        // SSO session stays one, so the two-factor policy leaves it alone.
        $via = AuthTokens::refreshTokenIsFromSso($refreshToken) ? TwoFactor::VIA_SSO : TwoFactor::VIA_REFRESH;

        return $this->respondWithToken($user, $via);
    }

    //logout the user
    public function logout()
    {
        //invalidate the token
        Auth::logout();

        //clear the refresh_token cookie
        $cookie = $this->refreshTokenCookie('', 0);
        return response()->json([
            'status' => 'success',
            'message' => 'Logout successful'
        ])->withCookie($cookie);
    }

    public function acceptReverseShareInvite(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'token' => 'required|string',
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

        try {
            $token = Crypt::decryptString($request->token);
        } catch (DecryptException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invalid or expired token'
            ], 401);
        }

        $user = Auth::setToken($token)->user();

        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized'
            ], 401);
        }

        $invite = ReverseShareInvite::where('guest_user_id', $user->id)->first();

        if (!$invite) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invite not found'
            ], 404);
        }

        // A withdrawn invite answers like an expired one.
        if ($invite->isExpired() || $invite->isRevoked()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invite expired'
            ], 404);
        }

        if ($invite->isFinished()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invite already used'
            ], 404);
        }

        // The invite and the emailed token stay valid until the guest's upload
        // creates a share, so a failed or abandoned upload can be retried
        // from the same link.
        return $this->respondWithToken($user);
    }

    /**
     * Register a new user via a liveshare invite token.
     */
    public function registerViaInvite(Request $request, string $token)
    {
        $invite = LiveshareInvite::where('token', $token)
            ->with('liveshare')
            ->first();

        if (!$invite) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invite not found'
            ], 404);
        }

        if (!$invite->canBeUsed()) {
            return response()->json([
                'status' => 'error',
                'message' => $invite->isExpired() ? 'This invite has expired' : 'This invite has been used up'
            ], 410);
        }

        User::normalizeRequestEmail($request);

        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'unique:users,email'],
            'password' => ['required', 'confirmed', PasswordRule::min(8)],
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

        // For email invites, verify the email matches
        if ($invite->type === 'email' && !$invite->isValidForEmail($request->email)) {
            return response()->json([
                'status' => 'error',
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

        // Log the user in and return JWT + liveshare info
        $token = Auth::login($user);

        if (!$token) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to create session'
            ], 500);
        }

        $refreshMinutes = config('jwt.refresh_token_ttl.web');
        $refreshToken = AuthTokens::issueRefreshToken($user, $refreshMinutes);
        $cookie = $this->refreshTokenCookie($refreshToken, $refreshMinutes);

        return response()->json([
            'status' => 'success',
            'message' => 'Registration successful',
            'data' => [
                'access_token' => $token,
                'token_type' => 'Bearer',
                'expires_in' => config('jwt.ttl') * 60,
                'guest' => false,
                'liveshare_long_id' => $invite->liveshare->long_id,
            ]
        ])->withCookie($cookie);
    }

    /**
     * The refresh_token cookie. It is marked Secure when the request came in
     * over HTTPS, either directly or through a proxy listed in the trusted
     * proxies setting. Over plain HTTP it is sent without the flag, because
     * browsers drop Secure cookies set on an http:// page and login would
     * stop working for installs that run without TLS on a LAN.
     */
    private function refreshTokenCookie(string $value, int $minutes)
    {
        return cookie('refresh_token', $value, $minutes, null, null, request()->isSecure(), true);
    }

    /**
     * Open a session. Every web path that signs someone in comes through
     * here and says how, so the second factor can't be skipped by a path
     * that forgets to ask for it.
     */
    private function respondWithToken($user, string $via = TwoFactor::VIA_PASSWORD)
    {
        $twoFactor = app(TwoFactor::class);
        if ($twoFactor->isRequired($user, $via)) {
            return $twoFactor->challengeResponse($user);
        }
        if ($twoFactor->needsSetup($user, $via)) {
            // A session from before the admin required two-factor ends here.
            // The next sign-in shows the setup screen.
            if ($via === TwoFactor::VIA_REFRESH) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'TWO_FACTOR_SETUP_REQUIRED',
                    'message' => 'Your administrator now requires two-factor authentication. Sign in again to set it up.',
                ], 401);
            }

            return $twoFactor->setupRequiredResponse($user);
        }

        $token = Auth::login($user);

        if (!$token) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized'
            ], 401);
        }

        $refreshMinutes = config('jwt.refresh_token_ttl.web');
        $refreshToken = AuthTokens::issueRefreshToken($user, $refreshMinutes, $via === TwoFactor::VIA_SSO);

        $cookie = $this->refreshTokenCookie($refreshToken, $refreshMinutes);

        return response()->json([
            'status' => 'success',
            'message' => 'Login successful',
            'data' => [
                'access_token' => $token,
                'token_type' => 'Bearer',
                'expires_in' => config('jwt.ttl') * 60,
                'guest' => $user->is_guest
            ]
        ])->withCookie($cookie);
    }

    public function forgotPassword(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|string|email',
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

        $request->merge(['email' => strtolower(trim($request->email))]);
        $user = User::where('email', $request->email)->first();

        if (!$user) {
            // just respond with success so we don't leak information
            return response()->json([
                'status' => 'success',
                'message' => 'Password reset email sent'
            ]);
        }

        $token = Password::createToken($user);

        sendEmail::dispatch($user->email, passwordResetMail::class, ['token' => $token, 'user' => $user]);

        return response()->json([
            'status' => 'success',
            'message' => 'Password reset email sent'
        ]);
    }

    public function resetPassword(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'token' => 'required|string',
            'email' => 'required|string|email',
            'password' => 'required|string|min:8|confirmed',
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

        $request->merge(['email' => strtolower(trim($request->email))]);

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

        $refreshMinutes = config('jwt.refresh_token_ttl.web');
        if ($status === Password::PASSWORD_RESET) {
            $user = User::where('email', $request->email)->first();

            // The password is changed either way, but an inactive account
            // gets no refresh cookie, the same as at login.
            if (!$user->active) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Account is not active'
                ], 403);
            }

            // The reset link only proves access to the email account, so a
            // user with 2FA still needs the second factor to sign in.
            $twoFactor = app(TwoFactor::class);
            if ($twoFactor->isRequired($user, TwoFactor::VIA_PASSWORD)) {
                return $twoFactor->challengeResponse(
                    $user,
                    'Your password has been changed. Enter a code to finish signing in.'
                );
            }
            if ($twoFactor->needsSetup($user, TwoFactor::VIA_PASSWORD)) {
                return $twoFactor->setupRequiredResponse(
                    $user,
                    'Your password has been changed. Your administrator requires two-factor authentication, so set it up to finish signing in.'
                );
            }

            $refreshToken = AuthTokens::issueRefreshToken($user, $refreshMinutes);
            $cookie = $this->refreshTokenCookie($refreshToken, $refreshMinutes);
            return response()->json([
                'status' => 'success',
                'message' => 'Password reset successfully'
            ])->withCookie($cookie);
        }

        return response()->json([
            'status' => 'error',
            'message' => 'Password reset failed'
        ], 400);
    }

    /**
     * Accept a reverse share invite by ID (for existing/authenticated users)
     * This requires the user to be logged in and their email must match the invite's recipient_email
     */
    public function acceptReverseShareInviteById(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'invite_id' => 'required|integer',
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

        $user = Auth::user();

        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized'
            ], 401);
        }

        $invite = ReverseShareInvite::find($request->invite_id);

        if (!$invite) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invite not found'
            ], 404);
        }

        // Verify the logged-in user's email matches the invite's recipient_email
        if (strtolower($user->email) !== strtolower($invite->recipient_email)) {
            return response()->json([
                'status' => 'error',
                'message' => 'This invite was sent to a different email address'
            ], 403);
        }

        // Anyone can type a new email into their profile, so a changed email
        // only counts once a password reset link sent to it has been used.
        if ($user->email_unconfirmed) {
            return response()->json([
                'status' => 'error',
                'message' => 'Please confirm your email address first: use "Forgot password" to send a reset link to it.'
            ], 403);
        }

        // A withdrawn invite answers like an expired one.
        if ($invite->isExpired() || $invite->isRevoked()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invite expired'
            ], 400);
        }

        if ($invite->isFinished()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invite already used'
            ], 400);
        }

        // Store the active invite ID on the user for the upload process to reference
        // We'll use the session or a simple approach - store it in the invite itself
        // by setting the guest_user_id to the current user's ID
        $invite->guest_user_id = $user->id;
        $invite->markAsUsed(); // Mark as used so UploadsController can find it

        return response()->json([
            'status' => 'success',
            'message' => 'Invite accepted. You can now upload files.',
            'data' => [
                'invite' => $invite
            ]
        ]);
    }
}
