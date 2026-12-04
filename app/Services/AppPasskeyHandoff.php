<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Lets the mobile app answer a sign-in challenge with a passkey.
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
 */
class AppPasskeyHandoff
{
    /** How long the app has to swap the one-time code for tokens. */
    public const CODE_TTL = 120;

    /** The app link is <scheme>://two-factor-callback?... */
    public const CALLBACK_HOST = 'two-factor-callback';

    public function __construct(private TwoFactor $twoFactor)
    {
    }

    public function start(string $twoFactorToken, string $callbackScheme, ?string $deviceName, string $pageUrl): array|JsonResponse
    {
        $user = $this->twoFactor->userForChallenge($twoFactorToken);
        if (!$user || !$user->passkeys()->exists()) {
            return $this->twoFactor->challengeExpired();
        }

        $state = Str::random(64);
        // A little longer than the challenge, so a page that finds the
        // challenge gone can still send the browser back to the app.
        Cache::put($this->stateKey($state), [
            'two_factor_token' => $twoFactorToken,
            'callback_scheme' => $callbackScheme,
            'device_name' => $deviceName,
        ], TwoFactor::CHALLENGE_TTL + 60);

        return [
            'authorization_url' => $pageUrl . '?' . http_build_query(['state' => $state]),
            'state' => $state,
            'expires_in' => TwoFactor::CHALLENGE_TTL,
        ];
    }

    public function options(string $state, Passkeys $passkeys): JsonResponse
    {
        $data = $this->stateData($state);
        if (!$data) {
            return $this->linkExpired();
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

        $result = $this->twoFactor->answerWithPasskey($data['two_factor_token'], $credential, $passkeys);
        if ($result instanceof JsonResponse) {
            return $this->backToAppIfFinal($result, $state, $data);
        }

        Cache::forget($this->stateKey($state));

        $code = Str::random(64);
        Cache::put($this->codeKey($code), [
            'user_id' => $result->id,
            'token_version' => (int) $result->token_version,
            'device_name' => $data['device_name'],
            'state' => hash('sha256', $state),
        ], self::CODE_TTL);

        return response()->json([
            'status' => 'success',
            'data' => [
                'redirect_url' => $this->appLink($data['callback_scheme'], ['code' => $code, 'state' => $state]),
            ],
        ]);
    }

    /**
     * Swap the one-time code for the user and the device name the app gave
     * at the start. Null if the code is unknown, used, expired or doesn't
     * belong to this state, or the account changed in the meantime.
     *
     * @return array{0: User, 1: ?string}|null
     */
    public function complete(string $code, string $state): ?array
    {
        $data = Cache::pull($this->codeKey($code));
        if (!is_array($data) || !hash_equals($data['state'], hash('sha256', $state))) {
            return null;
        }

        $user = User::find($data['user_id']);
        if (!$user || !$user->active || (int) $user->token_version !== $data['token_version']) {
            return null;
        }

        return [$user, $data['device_name']];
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
            'redirect_url' => $this->appLink($data['callback_scheme'], ['error' => $code, 'state' => $state]),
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

    private function appLink(string $scheme, array $query): string
    {
        return $scheme . '://' . self::CALLBACK_HOST . '?' . http_build_query($query);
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
