<?php

namespace App\Support;

use App\Models\Share;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Share passwords are checked on public routes, so wrong guesses are
 * counted. After 10 wrong passwords for one share, or 30 across all shares,
 * from the same IP address, that address has to wait 10 minutes.
 */
class SharePasswords
{
    private const PER_SHARE = 10;
    private const PER_IP = 30;
    private const DECAY_SECONDS = 600;
    private const THUMBNAIL_TOKEN_SECONDS = 6 * 3600;

    public static function tooManyAttempts(Share $share): bool
    {
        return RateLimiter::tooManyAttempts(self::shareKey($share), self::PER_SHARE)
            || RateLimiter::tooManyAttempts(self::ipKey(), self::PER_IP);
    }

    /**
     * Check a password and count it if it's wrong. Call tooManyAttempts()
     * first.
     */
    public static function check(Share $share, string $password): bool
    {
        if (Hash::check($password, $share->password)) {
            return true;
        }

        RateLimiter::hit(self::shareKey($share), self::DECAY_SECONDS);
        RateLimiter::hit(self::ipKey(), self::DECAY_SECONDS);

        return false;
    }

    /**
     * Seconds until this IP can try again.
     */
    public static function retryAfter(Share $share): int
    {
        return max(
            RateLimiter::availableIn(self::shareKey($share)),
            RateLimiter::availableIn(self::ipKey())
        );
    }

    /**
     * A token that stands in for the password on thumbnail URLs, given out
     * once the password has been checked. It only works for this share, for
     * a few hours, and stops working if the password is changed.
     */
    public static function thumbnailToken(Share $share): string
    {
        $expires = time() + self::THUMBNAIL_TOKEN_SECONDS;

        return $expires . '.' . self::signThumbnailToken($share, $expires);
    }

    public static function checkThumbnailToken(Share $share, string $token): bool
    {
        [$expires, $signature] = array_pad(explode('.', $token, 2), 2, '');

        if (!ctype_digit($expires) || (int) $expires < time()) {
            return false;
        }

        return hash_equals(self::signThumbnailToken($share, (int) $expires), $signature);
    }

    private static function signThumbnailToken(Share $share, int $expires): string
    {
        return hash_hmac('sha256', 'share-thumb|' . $share->id . '|' . $share->password . '|' . $expires, config('app.key'));
    }

    private static function shareKey(Share $share): string
    {
        return 'share-password:' . $share->id . ':' . request()->ip();
    }

    private static function ipKey(): string
    {
        return 'share-password-ip:' . request()->ip();
    }
}
