<?php

namespace App\Support;

use App\Models\User;
use App\Services\SettingsService;
use App\Services\TwoFactor;
use Laravel\Sanctum\NewAccessToken;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Personal API tokens, for scripts and tools that upload and manage shares.
 *
 * A token only works on /api/v1 and for tusd uploads. Every other route
 * takes a session (JWT) only, so a leaked token can't change the password,
 * touch two-factor, read settings or make more tokens. A token also never
 * gets its owner's admin rights.
 */
final class ApiTokens
{
    public const SETTING_ENABLED = 'api_tokens_enabled';

    public const MAX_PER_USER = 25;

    /** List and view your own shares. */
    public const SHARES_READ = 'shares:read';

    /** Upload files and create shares. */
    public const SHARES_CREATE = 'shares:create';

    /** Expire, extend, limit and delete your own shares. */
    public const SHARES_MANAGE = 'shares:manage';

    /** Send a reverse share invite. */
    public const REVERSE_SHARES_CREATE = 'reverse-shares:create';

    public const ABILITIES = [
        self::SHARES_READ,
        self::SHARES_CREATE,
        self::SHARES_MANAGE,
        self::REVERSE_SHARES_CREATE,
    ];

    /**
     * Set on the request that /api/v1 hands to the normal share creation
     * code, so that code can tell the share came from a token.
     */
    public const REQUEST_FLAG = 'via_api_token';

    /**
     * Whether the admin allows API tokens. On when the setting is true, or
     * isn't there at all. Any other stored value counts as off.
     */
    public static function enabled(): bool
    {
        $value = app(SettingsService::class)->get(self::SETTING_ENABLED);

        return $value === null || $value === true;
    }

    public static function looksLikeToken(?string $token): bool
    {
        $prefix = (string) config('sanctum.token_prefix');

        return $token !== null && $prefix !== '' && str_starts_with($token, $prefix);
    }

    /**
     * The token as the user sees it. Sanctum returns "<id>|<token>", and
     * accepts the second part on its own, which starts with "erugo_" and is
     * easier to recognise in a config file or a leaked log.
     */
    public static function plainText(NewAccessToken $token): string
    {
        return explode('|', $token->plainTextToken, 2)[1];
    }

    /**
     * Why this account can't use a token right now, as [code, message], or
     * null if it can. These are the checks a sign-in makes, so a token
     * doesn't keep working for an account that could no longer sign in.
     */
    public static function accountProblem(User $user): ?array
    {
        if (!$user->active) {
            return ['ACCOUNT_INACTIVE', 'Account is not active'];
        }

        if ($user->is_guest) {
            return ['API_TOKENS_NOT_AVAILABLE', 'API tokens are not available for this account'];
        }

        // Set when an admin forces a password reset, usually because the
        // account may be in someone else's hands.
        if ($user->must_change_password) {
            return ['PASSWORD_CHANGE_REQUIRED', 'Sign in and change your password before using this token'];
        }

        // Same rule as a password sign-in. People who only sign in with an
        // external provider are left alone, as they are there.
        if ($user->hasUsablePassword() && app(TwoFactor::class)->needsSetup($user, TwoFactor::VIA_PASSWORD)) {
            return ['TWO_FACTOR_SETUP_REQUIRED', 'Sign in and set up two-factor authentication before using this token'];
        }

        return null;
    }

    /**
     * The valid, unexpired token for a bearer string, or null.
     */
    public static function find(?string $plainText): ?PersonalAccessToken
    {
        if (!$plainText) {
            return null;
        }

        $token = PersonalAccessToken::findToken($plainText);

        if (!$token || ($token->expires_at && $token->expires_at->isPast())) {
            return null;
        }

        return $token->tokenable instanceof User ? $token : null;
    }

    /**
     * The user a token may upload for through tusd, or null. tusd passes the
     * upload's Authorization header to the hooks, which is all there is to
     * go on, so this makes the same checks as the /api/v1 middleware.
     */
    public static function userForUpload(?string $plainText): ?User
    {
        if (!self::enabled()) {
            return null;
        }

        $token = self::find($plainText);
        if (!$token || !$token->can(self::SHARES_CREATE)) {
            return null;
        }

        $user = $token->tokenable;

        // Restricted users can't create shares, so there is nothing a token
        // could do with their upload.
        if (self::accountProblem($user) !== null || $user->isRestricted()) {
            return null;
        }

        // Keep "last used" honest without writing on every tusd hook.
        if (!$token->last_used_at || $token->last_used_at->lt(now()->subMinute())) {
            $token->forceFill(['last_used_at' => now()])->save();
        }

        return $user;
    }
}
