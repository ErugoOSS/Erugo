<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Passkeys;
use App\Services\SettingsService;
use App\Services\Totp;
use App\Services\TwoFactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;

/**
 * Turning two-factor authentication on and off, for users themselves and for
 * admins resetting someone who lost their phone. Signing in with the second
 * factor is in AuthController and AppAuthController.
 *
 * Errors here are 422, never 401 or 403: the web client signs the user out
 * when an authenticated request gets either of those.
 *
 * Based on the community fork moutonnoireu/erugo-security (MIT).
 */
class TwoFactorController extends Controller
{
    private const SETUP_TTL = 900;

    public function __construct(private TwoFactor $twoFactor)
    {
    }

    public function status(): JsonResponse
    {
        $user = $this->currentUser();
        if ($user instanceof JsonResponse) {
            return $user;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->statusData($user),
        ]);
    }

    /**
     * Start setting up an authenticator app. The new secret is kept aside
     * until a code from the app proves it was saved.
     */
    public function totpSetup(Request $request): JsonResponse
    {
        $user = $this->currentUser();
        if ($user instanceof JsonResponse) {
            return $user;
        }
        if ($error = $this->checkPassword($request, $user)) {
            return $error;
        }

        $secret = Totp::generateSecret();
        Cache::put($this->pendingTotpKey($user), encrypt($secret), self::SETUP_TTL);

        return response()->json([
            'status' => 'success',
            'data' => [
                'secret' => $secret,
                'otpauth_uri' => Totp::provisioningUri($secret, $user->email, $this->issuer()),
            ],
        ]);
    }

    public function totpConfirm(Request $request): JsonResponse
    {
        $request->validate(['code' => 'required|string|max:16']);

        $user = $this->currentUser();
        if ($user instanceof JsonResponse) {
            return $user;
        }

        $pending = Cache::get($this->pendingTotpKey($user));
        if (!$pending) {
            return $this->error('TWO_FACTOR_SETUP_EXPIRED', 'Setup timed out. Please start again.');
        }

        $secret = decrypt($pending);
        $step = Totp::verify($secret, $request->code);
        if ($step === null) {
            return $this->error('TWO_FACTOR_INVALID_CODE', 'That code is not right');
        }

        $firstFactor = !$this->twoFactor->isEnabledFor($user);
        $user->forceFill([
            'totp_secret' => $secret,
            'totp_enabled_at' => now(),
            'totp_last_timestep' => $step,
        ])->save();
        Cache::forget($this->pendingTotpKey($user));

        return $this->statusWithCodes($user, $firstFactor ? $this->twoFactor->regenerateRecoveryCodes($user) : null);
    }

    public function totpDisable(Request $request): JsonResponse
    {
        $user = $this->currentUser();
        if ($user instanceof JsonResponse) {
            return $user;
        }
        if ($error = $this->checkPassword($request, $user)) {
            return $error;
        }

        $user->forceFill(['totp_secret' => null, 'totp_enabled_at' => null, 'totp_last_timestep' => null])->save();
        $this->twoFactor->dropRecoveryCodesIfUnused($user);

        return $this->status();
    }

    public function passkeyOptions(Request $request, Passkeys $passkeys): JsonResponse
    {
        $user = $this->currentUser();
        if ($user instanceof JsonResponse) {
            return $user;
        }
        if ($error = $this->checkPassword($request, $user)) {
            return $error;
        }

        return response()->json([
            'status' => 'success',
            'data' => ['options' => $passkeys->registrationOptions($user)],
        ]);
    }

    public function passkeyRegister(Request $request, Passkeys $passkeys): JsonResponse
    {
        $request->validate([
            'name' => 'nullable|string|max:100',
            'credential' => 'required|array',
        ]);

        $user = $this->currentUser();
        if ($user instanceof JsonResponse) {
            return $user;
        }

        $firstFactor = !$this->twoFactor->isEnabledFor($user);

        try {
            // Only works within a few minutes of passkeyOptions, which asked
            // for the password.
            $passkeys->register($user, $request->input('credential'), (string) $request->input('name', ''));
        } catch (\Throwable $e) {
            report($e);
            return $this->error('PASSKEY_REGISTRATION_FAILED', 'The passkey could not be added');
        }

        return $this->statusWithCodes($user, $firstFactor ? $this->twoFactor->regenerateRecoveryCodes($user) : null);
    }

    public function passkeyDelete(Request $request, int $id): JsonResponse
    {
        $user = $this->currentUser();
        if ($user instanceof JsonResponse) {
            return $user;
        }
        if ($error = $this->checkPassword($request, $user)) {
            return $error;
        }

        $user->passkeys()->whereKey($id)->delete();
        $this->twoFactor->dropRecoveryCodesIfUnused($user);

        return $this->status();
    }

    public function regenerateRecoveryCodes(Request $request): JsonResponse
    {
        $user = $this->currentUser();
        if ($user instanceof JsonResponse) {
            return $user;
        }
        if ($error = $this->checkPassword($request, $user)) {
            return $error;
        }
        if (!$this->twoFactor->isEnabledFor($user)) {
            return $this->error('TWO_FACTOR_NOT_ENABLED', 'Two-factor authentication is not on');
        }

        return $this->statusWithCodes($user, $this->twoFactor->regenerateRecoveryCodes($user));
    }

    /**
     * Admin: remove every second factor of a user who lost their device.
     */
    public function adminReset(int $id): JsonResponse
    {
        $user = User::where('is_guest', false)->findOrFail($id);
        $this->twoFactor->disableAll($user);

        return response()->json([
            'status' => 'success',
            'message' => 'Two-factor authentication turned off for this user',
        ]);
    }

    // ----- helpers ------------------------------------------------------------

    /**
     * The status plus new recovery codes, to show once. Make the codes before
     * calling this, so the count in the status includes them.
     */
    private function statusWithCodes(User $user, ?array $codes): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data' => array_merge($this->statusData($user), ['recovery_codes' => $codes]),
        ]);
    }

    private function statusData(User $user): array
    {
        $user->refresh();

        return [
            'enabled' => $this->twoFactor->isEnabledFor($user),
            'totp_enabled' => $user->totp_enabled_at !== null,
            'passkeys' => $user->passkeys()->orderBy('created_at')->get(['id', 'name', 'created_at', 'last_used_at']),
            'recovery_codes_remaining' => $this->twoFactor->remainingRecoveryCodes($user),
        ];
    }

    /**
     * Guests (reverse share uploaders) can't sign in with a password, so
     * there's nothing for them to protect.
     */
    private function currentUser(): User|JsonResponse
    {
        $user = Auth::user();
        if (!$user || $user->is_guest) {
            return $this->error('TWO_FACTOR_NOT_AVAILABLE', 'Two-factor authentication is not available for this account');
        }

        return $user;
    }

    /**
     * Changing the second factor needs the current password, so someone who
     * only has a session (an unlocked laptop) can't lock the owner out or
     * add their own factor.
     */
    private function checkPassword(Request $request, User $user): ?JsonResponse
    {
        $password = (string) $request->input('password', '');
        if ($password === '' || !Hash::check($password, $user->password)) {
            return $this->error('INVALID_PASSWORD', 'Current password is incorrect');
        }

        return null;
    }

    private function error(string $code, string $message): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'code' => $code,
            'message' => $message,
        ], 422);
    }

    private function pendingTotpKey(User $user): string
    {
        return 'two-factor:totp-setup:' . $user->id;
    }

    private function issuer(): string
    {
        return (string) (app(SettingsService::class)->get('application_name') ?: 'Erugo');
    }
}
