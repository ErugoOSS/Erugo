<?php

namespace App\Services;

use App\Models\User;
use App\Support\AppPkce;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Lets the mobile app use a passkey, either as the second step of signing in
 * or, when the admin allows it, to sign in with nothing else.
 *
 * A passkey belongs to the server's domain, and an iOS app can only use a
 * domain's passkeys if the domain is built into the app, which can't work for
 * self-hosted servers. So the app opens a page on the server in a browser
 * sheet, the passkey check runs there, and the page sends the browser back to
 * the app with a one-time code that the app swaps for its tokens. It works the
 * same way as the app's SSO sign-in.
 *
 *  1. start():    the app hands over its challenge token and gets a page link
 *                 and a state value. The state stands in for the challenge
 *                 token, so the token never goes into a URL.
 *  2. options() and answer(): the page runs the passkey check through the
 *                 normal two-factor code, with its attempt limits. On success
 *                 it gets the app link with a one-time code.
 *  3. complete(): the app swaps the code and state for the user.
 *
 * startSignIn() begins the passkey-only version. There's no challenge token:
 * the page asks for any passkey saved for this server, and the passkey says
 * whose it is. Its app link goes to a different host, so the app can't mix
 * the two up.
 */
class AppPasskeyHandoff
{
    /** How long the app has to swap the one-time code for tokens. */
    public const CODE_TTL = 120;

    /** The app link is <scheme>://two-factor-callback?... */
    public const CALLBACK_HOST = 'two-factor-callback';

    /** The app link for a passkey-only sign-in is <scheme>://passkey-callback?... */
    public const SIGN_IN_CALLBACK_HOST = 'passkey-callback';

    /** How long a passkey-only sign-in link lasts. */
    public const SIGN_IN_TTL = 300;

    private const MODE_SECOND_FACTOR = 'second_factor';
    private const MODE_SIGN_IN = 'sign_in';

    public function __construct(private TwoFactor $twoFactor)
    {
    }

    public function start(string $twoFactorToken, string $callbackScheme, ?string $deviceName, string $pageUrl, ?string $codeChallenge = null): array|JsonResponse
    {
        $user = $this->twoFactor->userForChallenge($twoFactorToken);
        if (!$user || !$user->passkeys()->exists()) {
            return $this->twoFactor->challengeExpired();
        }

        $state = Str::random(64);
        // A little longer than the challenge, so a page that finds the
        // challenge gone can still send the browser back to the app.
        Cache::put($this->stateKey($state), [
            'mode' => self::MODE_SECOND_FACTOR,
            'two_factor_token' => $twoFactorToken,
            'callback_scheme' => $callbackScheme,
            'device_name' => $deviceName,
            'code_challenge' => $codeChallenge,
        ], TwoFactor::CHALLENGE_TTL + 60);

        return [
            'authorization_url' => $pageUrl . '?' . http_build_query(['state' => $state]),
            'state' => $state,
            'expires_in' => TwoFactor::CHALLENGE_TTL,
        ];
    }

    /** Begin a passkey-only sign-in. The caller checks it's turned on. */
    public function startSignIn(string $callbackScheme, ?string $deviceName, string $pageUrl, ?string $codeChallenge = null): array
    {
        $state = Str::random(64);
        Cache::put($this->stateKey($state), [
            'mode' => self::MODE_SIGN_IN,
            'callback_scheme' => $callbackScheme,
            'device_name' => $deviceName,
            'code_challenge' => $codeChallenge,
        ], self::SIGN_IN_TTL);

        return [
            'authorization_url' => $pageUrl . '?' . http_build_query(['state' => $state]),
            'state' => $state,
            'expires_in' => self::SIGN_IN_TTL,
        ];
    }

    public function options(string $state, Passkeys $passkeys): JsonResponse
    {
        $data = $this->stateData($state);
        if (!$data) {
            return $this->linkExpired();
        }

        if ($this->isSignIn($data)) {
            if (!$this->twoFactor->passkeyLoginEnabled()) {
                return $this->signInTurnedOff($state, $data);
            }

            return response()->json([
                'status' => 'success',
                'data' => ['options' => $passkeys->discoverableOptions($this->signInToken($state))],
            ]);
        }

        return $this->backToAppIfFinal(
            $this->twoFactor->passkeyOptions($data['two_factor_token'], $passkeys),
            $state,
            $data
        );
    }

    public function answer(string $state, array $credential, Passkeys $passkeys): JsonResponse
    {
        $data = $this->stateData($state);
        if (!$data) {
            return $this->linkExpired();
        }

        if ($this->isSignIn($data)) {
            if (!$this->twoFactor->passkeyLoginEnabled()) {
                return $this->signInTurnedOff($state, $data);
            }

            // Unknown passkey, wrong account or a failed check all get the
            // same answer, as on the web, and the page can try again.
            $user = $passkeys->verifyDiscoverable($this->signInToken($state), $credential);
            if (!$user || $user->is_guest) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'PASSKEY_LOGIN_FAILED',
                    'message' => 'This passkey could not be used to sign in',
                ], 401);
            }

            return $this->sendCodeToApp($user, $state, $data);
        }

        $result = $this->twoFactor->answerWithPasskey($data['two_factor_token'], $credential, $passkeys);
        if ($result instanceof JsonResponse) {
            return $this->backToAppIfFinal($result, $state, $data);
        }

        return $this->sendCodeToApp($result, $state, $data);
    }

    /**
     * Swap the one-time code for the user and the device name the app gave
     * at the start. Null if the code is unknown, used, expired, doesn't
     * belong to this state or this kind of sign-in, or the password changed
     * in the meantime, or the sign-in started with a PKCE challenge that
     * $verifier doesn't fit (see AppPkce).
     *
     * A second-step code also needs an active account. A passkey-only code
     * doesn't, so the app can be told why it can't sign in, as it would be
     * after typing a password.
     *
     * @return array{0: User, 1: ?string}|null
     */
    public function complete(string $code, string $state, bool $signIn = false, ?string $verifier = null): ?array
    {
        $data = Cache::pull($this->codeKey($code));
        if (!is_array($data) || !hash_equals($data['state'], hash('sha256', $state))) {
            return null;
        }
        if (!AppPkce::matches($data['code_challenge'] ?? null, $verifier)) {
            return null;
        }
        if (($data['mode'] ?? self::MODE_SECOND_FACTOR) !== ($signIn ? self::MODE_SIGN_IN : self::MODE_SECOND_FACTOR)) {
            return null;
        }

        $user = User::find($data['user_id']);
        if (!$user || (int) $user->token_version !== $data['token_version']) {
            return null;
        }
        if (!$signIn && !$user->active) {
            return null;
        }

        return [$user, $data['device_name']];
    }

    private function sendCodeToApp(User $user, string $state, array $data): JsonResponse
    {
        Cache::forget($this->stateKey($state));

        $code = Str::random(64);
        Cache::put($this->codeKey($code), [
            'mode' => $data['mode'] ?? self::MODE_SECOND_FACTOR,
            'user_id' => $user->id,
            'token_version' => (int) $user->token_version,
            'device_name' => $data['device_name'],
            'state' => hash('sha256', $state),
            'code_challenge' => $data['code_challenge'] ?? null,
        ], self::CODE_TTL);

        return response()->json([
            'status' => 'success',
            'data' => [
                'redirect_url' => $this->appLink($data, ['code' => $code, 'state' => $state]),
            ],
        ]);
    }

    /** The admin turned passkey sign-in off after the app started. */
    private function signInTurnedOff(string $state, array $data): JsonResponse
    {
        Cache::forget($this->stateKey($state));

        return response()->json([
            'status' => 'error',
            'code' => 'PASSKEY_LOGIN_DISABLED',
            'message' => 'Signing in with a passkey is not turned on',
            'data' => [
                'redirect_url' => $this->appLink($data, ['error' => 'PASSKEY_LOGIN_DISABLED', 'state' => $state]),
            ],
        ], 404);
    }

    /**
     * When the challenge is gone or the account is locked, trying again on
     * the page can't help, so add a link that takes the browser back to the
     * app with the error.
     */
    private function backToAppIfFinal(JsonResponse $response, string $state, array $data): JsonResponse
    {
        $body = $response->getData(true);
        $code = $body['code'] ?? null;
        if (!in_array($code, ['TWO_FACTOR_EXPIRED', 'TWO_FACTOR_LOCKED'], true)) {
            return $response;
        }

        Cache::forget($this->stateKey($state));
        $body['data'] = array_merge($body['data'] ?? [], [
            'redirect_url' => $this->appLink($data, ['error' => $code, 'state' => $state]),
        ]);

        return $response->setData($body);
    }

    /** The page's link is unknown or out of date, so there's no app to send it back to. */
    private function linkExpired(): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'code' => 'TWO_FACTOR_EXPIRED',
            'message' => 'This sign-in link has expired. Go back to the app and sign in again.',
        ], 422);
    }

    private function stateData(string $state): ?array
    {
        $data = Cache::get($this->stateKey($state));

        return is_array($data) ? $data : null;
    }

    private function appLink(array $data, array $query): string
    {
        $host = $this->isSignIn($data) ? self::SIGN_IN_CALLBACK_HOST : self::CALLBACK_HOST;

        return $data['callback_scheme'] . '://' . $host . '?' . http_build_query($query);
    }

    private function isSignIn(array $data): bool
    {
        return ($data['mode'] ?? null) === self::MODE_SIGN_IN;
    }

    /** The key for the passkey options, which only the page and server know. */
    private function signInToken(string $state): string
    {
        return 'app:' . hash('sha256', $state);
    }

    private function stateKey(string $state): string
    {
        return 'two-factor:app-passkey:state:' . hash('sha256', $state);
    }

    private function codeKey(string $code): string
    {
        return 'two-factor:app-passkey:code:' . hash('sha256', $code);
    }
}
