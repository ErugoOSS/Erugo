<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use ParagonIE\ConstantTime\Base32;

/**
 * Second factor for password sign-in: an authenticator app (TOTP), passkeys
 * and single-use recovery codes. Users turn it on for themselves, and admins
 * can require it for admins or for everyone (mfa_required_for).
 *
 * After a correct password, a user with a second factor gets a short-lived
 * challenge token instead of a session. The session is issued once a code or
 * passkey is checked against that token.
 *
 * A user who must have a second factor but has none gets a setup token
 * instead. It only works for adding a first factor, and the session is
 * issued once one is added.
 *
 * Based on erugo-security by moutonnoireu (MIT):
 * https://github.com/moutonnoireu/erugo-security
 */
class TwoFactor
{
    /**
     * How a session is being opened. Every path that hands out a session
     * says which one it is, and only the last four skip the second factor.
     * Anything else, including a path added later that forgets to say, is
     * treated as a password sign-in.
     */
    public const VIA_PASSWORD = 'password';
    /**
     * Renewing a password session. The refresh token was only issued after
     * the second factor, but the policy may have changed since, so a user
     * who now has to set one up is turned away.
     */
    public const VIA_REFRESH = 'refresh';
    /** External sign-in. The identity provider does its own checks. */
    public const VIA_SSO = 'sso';
    /** The second factor was just checked. */
    public const VIA_SECOND_FACTOR = 'second_factor';
    /**
     * Signed in with just a passkey, with user verification (PIN, fingerprint
     * or face). That is something the user has and something they know or
     * are, so it counts as both steps. The passkey is also a second factor
     * on the account, so the admin policy is met too.
     */
    public const VIA_PASSKEY = 'passkey';

    /**
     * Admin policy: who must use a second factor. The key and values are
     * erugo-security's, so a server moving from it keeps its admin's choice.
     */
    public const SETTING_REQUIRED_FOR = 'mfa_required_for';
    public const POLICY_NONE = 'none';
    public const POLICY_ADMINS = 'admins';
    public const POLICY_EVERYONE = 'everyone';
    public const POLICIES = [self::POLICY_NONE, self::POLICY_ADMINS, self::POLICY_EVERYONE];

    /** Admin setting: sign in with just a passkey. erugo-security's key. */
    public const SETTING_PASSKEY_LOGIN = 'passkey_login_enabled';

    public const CHALLENGE_TTL = 300;
    /** How long a setup token, or a new authenticator secret, waits for a code. */
    public const SETUP_TTL = 900;
    public const MAX_CHALLENGE_ATTEMPTS = 5;
    public const RECOVERY_CODE_COUNT = 10;

    /**
     * Wrong codes allowed per user, across every challenge. A new challenge
     * only needs the password, so without this an attacker who has the
     * password could keep guessing codes.
     */
    public const FAILURES_PER_15_MINUTES = 10;
    public const FAILURES_PER_DAY = 30;

    public function isEnabledFor(User $user): bool
    {
        return $user->totp_enabled_at !== null || $user->passkeys()->exists();
    }

    /**
     * Whether opening a session this way needs the second factor first.
     */
    public function isRequired(User $user, string $via): bool
    {
        if (in_array($via, [self::VIA_REFRESH, self::VIA_SSO, self::VIA_SECOND_FACTOR, self::VIA_PASSKEY], true)) {
            return false;
        }

        return $this->isEnabledFor($user);
    }

    /**
     * Whether the admin policy says this user must have a second factor.
     * Guests can't sign in with a password, so it never applies to them.
     */
    public function isRequiredFor(User $user): bool
    {
        if ($user->is_guest) {
            return false;
        }

        return match ($this->policy()) {
            self::POLICY_EVERYONE => true,
            self::POLICY_ADMINS => (bool) $user->admin,
            default => false,
        };
    }

    public function policy(): string
    {
        $value = app(SettingsService::class)->get(self::SETTING_REQUIRED_FOR);

        return in_array($value, self::POLICIES, true) ? $value : self::POLICY_NONE;
    }

    /**
     * Whether the user must add a second factor before this session can be
     * opened. SSO sign-ins are left alone: the identity provider does its own
     * checks. Refreshing a password session is not, so turning the policy on
     * reaches people who are already signed in within the hour.
     */
    public function needsSetup(User $user, string $via): bool
    {
        if (in_array($via, [self::VIA_SSO, self::VIA_SECOND_FACTOR, self::VIA_PASSKEY], true)) {
            return false;
        }

        return $this->isRequiredFor($user) && !$this->isEnabledFor($user);
    }

    /** Whether the admin lets people sign in with just a passkey. Off unless set. */
    public function passkeyLoginEnabled(): bool
    {
        return app(SettingsService::class)->get(self::SETTING_PASSKEY_LOGIN) === true;
    }

    /**
     * Whether removing this factor would leave a user who must have two-factor
     * with none. Recovery codes don't count: they're only a way back in.
     */
    public function wouldRemoveLastRequiredFactor(User $user, bool $removingTotp = false, ?int $removingPasskeyId = null): bool
    {
        if (!$this->isRequiredFor($user)) {
            return false;
        }

        $totpLeft = $user->totp_enabled_at !== null && !$removingTotp;
        $passkeysLeft = $user->passkeys()
            ->when($removingPasskeyId !== null, fn ($q) => $q->whereKeyNot($removingPasskeyId))
            ->exists();

        return !$totpLeft && !$passkeysLeft;
    }

    /** @return string[] */
    public function methodsFor(User $user): array
    {
        $methods = [];
        if ($user->totp_enabled_at !== null) {
            $methods[] = 'totp';
        }
        if ($user->passkeys()->exists()) {
            $methods[] = 'passkey';
        }
        if ($this->remainingRecoveryCodes($user) > 0) {
            $methods[] = 'recovery';
        }

        return $methods;
    }

    // ----- sign-in challenge -------------------------------------------------

    /**
     * What a sign-in gets back instead of a session: a challenge token and
     * the methods the user can answer it with.
     */
    public function challengePayload(User $user): array
    {
        return [
            'two_factor_token' => $this->createChallenge($user),
            'methods' => $this->methodsFor($user),
            'expires_in' => self::CHALLENGE_TTL,
        ];
    }

    /**
     * The response for a sign-in that needs the second factor. It's an error
     * status with a code, the same way EMAIL_NOT_VERIFIED works, so app
     * builds that don't know about 2FA show the message instead of looking
     * for tokens that aren't there.
     */
    public function challengeResponse(User $user, ?string $message = null): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'code' => 'TWO_FACTOR_REQUIRED',
            'message' => $message ?? 'Two-factor authentication is on for this account. Enter a code to finish signing in.',
            'data' => $this->challengePayload($user),
        ], 403);
    }

    public function createChallenge(User $user): string
    {
        $token = Str::random(64);
        Cache::put($this->challengeKey($token), [
            'user_id' => $user->id,
            'attempts' => 0,
            // A password change while the challenge is open ends it.
            'token_version' => (int) $user->token_version,
        ], self::CHALLENGE_TTL);

        return $token;
    }

    public function userForChallenge(?string $token): ?User
    {
        if (!is_string($token) || $token === '') {
            return null;
        }

        $data = Cache::get($this->challengeKey($token));
        if (!is_array($data)) {
            return null;
        }

        $user = User::find($data['user_id']);
        if (!$user || !$user->active || (int) $user->token_version !== (int) $data['token_version']) {
            return null;
        }

        return $user;
    }

    /** Count a wrong answer. The challenge is dropped after MAX_CHALLENGE_ATTEMPTS. */
    public function failChallenge(string $token, User $user): void
    {
        RateLimiter::hit($this->failureKey($user, 'short'), 15 * 60);
        RateLimiter::hit($this->failureKey($user, 'day'), 24 * 60 * 60);

        $key = $this->challengeKey($token);
        $data = Cache::get($key);
        if (!is_array($data)) {
            return;
        }

        $data['attempts']++;
        if ($data['attempts'] >= self::MAX_CHALLENGE_ATTEMPTS) {
            Cache::forget($key);
            return;
        }

        Cache::put($key, $data, self::CHALLENGE_TTL);
    }

    /**
     * Seconds until this user may try another code, or 0 if they can now.
     */
    public function lockedOutFor(User $user): int
    {
        foreach ([['short', self::FAILURES_PER_15_MINUTES], ['day', self::FAILURES_PER_DAY]] as [$window, $max]) {
            $key = $this->failureKey($user, $window);
            if (RateLimiter::tooManyAttempts($key, $max)) {
                return max(1, RateLimiter::availableIn($key));
            }
        }

        return 0;
    }

    // ----- first-time setup when the policy requires it ----------------------

    /**
     * The web sign-in response for a user who must set up two-factor first.
     * The setup token only works on the auth/two-factor/setup endpoints.
     */
    public function setupRequiredResponse(User $user, ?string $message = null): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'code' => 'TWO_FACTOR_SETUP_REQUIRED',
            'message' => $message ?? 'Your administrator requires two-factor authentication. Set it up to finish signing in.',
            'data' => [
                'setup_token' => $this->createSetupToken($user),
                'expires_in' => self::SETUP_TTL,
            ],
        ], 403);
    }

    /**
     * The same for the app API, without a token: the app can't add a second
     * factor, so the user has to do it on the web first.
     */
    public function setupOnWebResponse(int $status = 403): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'code' => 'TWO_FACTOR_SETUP_REQUIRED',
            'message' => 'Your administrator requires two-factor authentication. Sign in on the web to set it up, then sign in here again.',
        ], $status);
    }

    public function createSetupToken(User $user): string
    {
        $token = Str::random(64);
        Cache::put($this->setupKey($token), [
            'user_id' => $user->id,
            'token_version' => (int) $user->token_version,
        ], self::SETUP_TTL);

        return $token;
    }

    /**
     * The user a setup token belongs to. Once they have a factor the token
     * stops working, so a second token from another sign-in can't add a
     * factor and open a session without the one already added.
     */
    public function userForSetupToken(?string $token): ?User
    {
        if (!is_string($token) || $token === '') {
            return null;
        }

        $data = Cache::get($this->setupKey($token));
        if (!is_array($data)) {
            return null;
        }

        $user = User::find($data['user_id']);
        if (!$user || !$user->active || $user->is_guest
            || (int) $user->token_version !== (int) $data['token_version']
            || $this->isEnabledFor($user)) {
            return null;
        }

        return $user;
    }

    public function completeSetup(string $token): void
    {
        Cache::forget($this->setupKey($token));
    }

    public function setupExpired(): JsonResponse
    {
        return $this->error('TWO_FACTOR_SETUP_EXPIRED', 'Setup timed out. Please sign in again.');
    }

    private function setupKey(string $token): string
    {
        return 'two-factor:setup:' . hash('sha256', $token);
    }

    // ----- adding a factor (My Account and first-time setup) ---------------

    /**
     * Start adding an authenticator app. The new secret is kept aside until
     * a code from the app proves it was saved.
     *
     * @return array{secret: string, otpauth_uri: string}
     */
    public function startTotp(User $user): array
    {
        $secret = Totp::generateSecret();
        Cache::put($this->pendingTotpKey($user), encrypt($secret), self::SETUP_TTL);

        return [
            'secret' => $secret,
            'otpauth_uri' => Totp::provisioningUri($secret, $user->email, $this->issuer()),
        ];
    }

    /**
     * Save the authenticator app once a code from it checks out. Returns the
     * new recovery codes when this is the user's first factor, null when
     * they already had codes, or the error response to send.
     *
     * @return array{recovery_codes: ?array}|JsonResponse
     */
    public function confirmTotp(User $user, string $code): array|JsonResponse
    {
        $pending = Cache::get($this->pendingTotpKey($user));
        if (!$pending) {
            return $this->error('TWO_FACTOR_SETUP_EXPIRED', 'Setup timed out. Please start again.');
        }

        $secret = decrypt($pending);
        $step = Totp::verify($secret, $code);
        if ($step === null) {
            return $this->error('TWO_FACTOR_INVALID_CODE', 'That code is not right');
        }

        $firstFactor = !$this->isEnabledFor($user);
        $user->forceFill([
            'totp_secret' => $secret,
            'totp_enabled_at' => now(),
            'totp_last_timestep' => $step,
        ])->save();
        Cache::forget($this->pendingTotpKey($user));

        return ['recovery_codes' => $firstFactor ? $this->regenerateRecoveryCodes($user) : null];
    }

    /**
     * Save a passkey. Only works within a few minutes of
     * Passkeys::registrationOptions(). Same return as confirmTotp().
     *
     * @return array{recovery_codes: ?array}|JsonResponse
     */
    public function addPasskey(User $user, array $credential, string $name, Passkeys $passkeys): array|JsonResponse
    {
        $firstFactor = !$this->isEnabledFor($user);

        try {
            $passkeys->register($user, $credential, $name);
        } catch (\Throwable $e) {
            report($e);
            return $this->error('PASSKEY_REGISTRATION_FAILED', 'The passkey could not be added');
        }

        return ['recovery_codes' => $firstFactor ? $this->regenerateRecoveryCodes($user) : null];
    }

    private function pendingTotpKey(User $user): string
    {
        return 'two-factor:totp-setup:' . $user->id;
    }

    private function issuer(): string
    {
        return (string) (app(SettingsService::class)->get('application_name') ?: 'Erugo');
    }

    /** Errors are 422: the web client signs the user out on 401 and 403. */
    private function error(string $code, string $message): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'code' => $code,
            'message' => $message,
        ], 422);
    }

    // ----- answering a challenge (shared by the web and app endpoints) -----

    /**
     * Check an authenticator or recovery code against a challenge. Returns
     * the user to sign in, or the error response to send.
     */
    public function answerWithCode(string $token, string $method, string $code): User|JsonResponse
    {
        $user = $this->userForChallenge($token);
        if (!$user) {
            return $this->challengeExpired();
        }
        if ($wait = $this->lockedOutFor($user)) {
            return $this->tooManyAttempts($wait);
        }

        $valid = $method === 'totp'
            ? $this->verifyTotp($user, $code)
            : $this->useRecoveryCode($user, $code);

        if (!$valid) {
            $this->failChallenge($token, $user);
            return response()->json([
                'status' => 'error',
                'code' => 'TWO_FACTOR_INVALID_CODE',
                'message' => 'That code is not right',
            ], 422);
        }

        $this->completeChallenge($token);
        RateLimiter::clear($this->failureKey($user, 'short'));

        return $user;
    }

    public function passkeyOptions(string $token, Passkeys $passkeys): JsonResponse
    {
        $user = $this->userForChallenge($token);
        if (!$user || !$user->passkeys()->exists()) {
            return $this->challengeExpired();
        }

        return response()->json([
            'status' => 'success',
            'data' => ['options' => $passkeys->authenticationOptions($user, $token)],
        ]);
    }

    public function answerWithPasskey(string $token, array $credential, Passkeys $passkeys): User|JsonResponse
    {
        $user = $this->userForChallenge($token);
        if (!$user) {
            return $this->challengeExpired();
        }
        if ($wait = $this->lockedOutFor($user)) {
            return $this->tooManyAttempts($wait);
        }

        if (!$passkeys->verify($user, $token, $credential)) {
            $this->failChallenge($token, $user);
            return response()->json([
                'status' => 'error',
                'code' => 'TWO_FACTOR_INVALID_PASSKEY',
                'message' => 'That passkey could not be checked',
            ], 422);
        }

        $this->completeChallenge($token);
        RateLimiter::clear($this->failureKey($user, 'short'));

        return $user;
    }

    public function challengeExpired(): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'code' => 'TWO_FACTOR_EXPIRED',
            'message' => 'Sign-in timed out. Please sign in again.',
        ], 422);
    }

    private function tooManyAttempts(int $seconds): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'code' => 'TWO_FACTOR_LOCKED',
            'message' => 'Too many wrong codes. Try again later.',
            'data' => ['retry_after' => $seconds],
        ], 429)->header('Retry-After', (string) $seconds);
    }

    public function completeChallenge(string $token): void
    {
        Cache::forget($this->challengeKey($token));
    }

    private function challengeKey(string $token): string
    {
        return 'two-factor:challenge:' . hash('sha256', $token);
    }

    private function failureKey(User $user, string $window): string
    {
        return 'two-factor:failures:' . $window . ':' . $user->id;
    }

    // ----- authenticator app -----------------------------------------------

    /**
     * Check a code from the user's authenticator app. The accepted time step
     * is saved in the same query that checks it is newer than the last one,
     * so two requests with the same code can't both get in.
     */
    public function verifyTotp(User $user, string $code): bool
    {
        if ($user->totp_enabled_at === null || !$user->totp_secret) {
            return false;
        }

        $step = Totp::verify($user->totp_secret, $code, $user->totp_last_timestep);
        if ($step === null) {
            return false;
        }

        $claimed = User::whereKey($user->id)
            ->where(fn ($q) => $q->whereNull('totp_last_timestep')->orWhere('totp_last_timestep', '<', $step))
            ->update(['totp_last_timestep' => $step]);

        $user->refresh();

        return $claimed === 1;
    }

    // ----- recovery codes ----------------------------------------------------

    /**
     * Replace the user's recovery codes and return the new ones. They are
     * shown once; only hashes are kept.
     *
     * @return string[]
     */
    public function regenerateRecoveryCodes(User $user): array
    {
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODE_COUNT; $i++) {
            $raw = strtolower(Base32::encodeUnpadded(random_bytes(7))); // 56 bits
            $codes[] = substr($raw, 0, 5) . '-' . substr($raw, 5, 6);
        }

        $user->forceFill([
            'two_factor_recovery_codes' => json_encode(array_map([$this, 'hashRecoveryCode'], $codes)),
        ])->save();

        return $codes;
    }

    /**
     * Use up a recovery code. The new list is only written if nobody else
     * changed it since it was read, so one code can't be spent twice.
     */
    public function useRecoveryCode(User $user, string $code): bool
    {
        $user->refresh();
        $stored = $user->getRawOriginal('two_factor_recovery_codes');
        $hashes = $this->recoveryCodeHashes($user);
        $candidate = $this->hashRecoveryCode($code);

        foreach ($hashes as $index => $hash) {
            if (hash_equals($hash, $candidate)) {
                unset($hashes[$index]);

                $updated = User::whereKey($user->id)
                    ->where('two_factor_recovery_codes', $stored)
                    ->update(['two_factor_recovery_codes' => Crypt::encryptString(json_encode(array_values($hashes)))]);

                $user->refresh();

                return $updated === 1;
            }
        }

        return false;
    }

    public function remainingRecoveryCodes(User $user): int
    {
        return count($this->recoveryCodeHashes($user));
    }

    /** @return string[] */
    private function recoveryCodeHashes(User $user): array
    {
        $decoded = json_decode((string) $user->two_factor_recovery_codes, true);

        return is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
    }

    private function hashRecoveryCode(string $code): string
    {
        $normalized = strtolower(preg_replace('/[^a-z0-9]/i', '', $code));

        return hash('sha256', $normalized);
    }

    /**
     * Drop the recovery codes once the last factor is gone.
     */
    public function dropRecoveryCodesIfUnused(User $user): void
    {
        $user->refresh();
        if (!$this->isEnabledFor($user)) {
            $user->forceFill(['two_factor_recovery_codes' => null])->save();
        }
    }

    /**
     * Remove every second factor of a user (lost device, admin reset).
     */
    public function disableAll(User $user): void
    {
        $user->passkeys()->delete();
        $user->forceFill([
            'totp_secret' => null,
            'totp_enabled_at' => null,
            'totp_last_timestep' => null,
            'two_factor_recovery_codes' => null,
        ])->save();
    }
}
