<?php

namespace App\Support;

use App\Jobs\sendEmail;
use App\Mail\shareAccessCodeMail;
use App\Models\Share;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Access to a share that only its recipients may download (require_email).
 *
 * A recipient proves their address in one of two ways:
 * - the link in the email Erugo sent them, which carries a token for that
 *   address and stays valid while they're a recipient;
 * - a 6-digit code emailed to the address they type in on the share page,
 *   which gets them a token for ACCESS_SECONDS.
 *
 * Tokens are signed with the app key and bound to the share and the address.
 * Each use looks the address up again, so removing a recipient ends their
 * access at once. They go in the X-Share-Access header, or an "access" field
 * for the download forms.
 */
class ShareRecipientAccess
{
    public const ACCESS_SECONDS = 24 * 3600;
    private const CODE_SECONDS = 15 * 60;
    // Wrong codes per address and share an hour, whichever code they were for
    private const CODE_ATTEMPTS = 5;
    // Codes sent per address and share an hour: from one IP address, and in
    // all. Requests per IP address overall are limited on the route (the
    // share-access-code limiter).
    private const SENDS_PER_ADDRESS_AND_IP = 3;
    private const SENDS_PER_ADDRESS = 10;
    private const SEND_DECAY_SECONDS = 3600;

    public static function normalize(string $email): string
    {
        return strtolower(trim($email));
    }

    /**
     * True when the request may see and download the share: it isn't
     * recipients-only, the request carries a recipient's token, or the
     * signed-in user owns it (or asked for it through a reverse share).
     * Admins aren't let in: that's the point of the setting.
     *
     * $user may be a closure, so callers that have to look the user up only
     * do so for a recipients-only share without a valid token.
     */
    public static function granted(Share $share, Request $request, User|Closure|null $user = null): bool
    {
        return self::holder($share, $request, $user) !== null;
    }

    /**
     * Who the request gets in as: '' for a share anyone may open, the
     * recipient's address, or "user:<id>" for the owner. Null when it doesn't
     * get in. Thumbnail links name the holder, so they stop working when the
     * holder loses access (see stillHolds).
     */
    public static function holder(Share $share, Request $request, User|Closure|null $user = null): ?string
    {
        if (!$share->isRecipientsOnly()) {
            return '';
        }

        $email = self::verifiedEmail($share, self::tokenFrom($request));
        if ($email !== null) {
            return $email;
        }

        $user = $user instanceof Closure ? $user() : $user;

        return $share->isOwnedBy($user) ? 'user:' . $user->id : null;
    }

    /** Whether a holder from holder() may still open the share. */
    public static function stillHolds(Share $share, string $holder): bool
    {
        if (!$share->isRecipientsOnly()) {
            return true;
        }
        if (str_starts_with($holder, 'user:')) {
            return $share->isOwnedBy(User::find((int) substr($holder, 5)));
        }

        return $holder !== '' && self::isRecipient($share, $holder);
    }

    private static function tokenFrom(Request $request): string
    {
        $token = $request->header('X-Share-Access');
        if ($token === null || $token === '') {
            $token = $request->input('access');
        }

        return is_string($token) ? $token : '';
    }

    /** For the link in the recipient's own email: valid while they're a recipient. */
    public static function personalToken(Share $share, string $email): string
    {
        return self::token($share, self::normalize($email), 0);
    }

    /** Handed out once a code was typed in correctly. */
    private static function sessionToken(Share $share, string $email): string
    {
        return self::token($share, self::normalize($email), time() + self::ACCESS_SECONDS);
    }

    /** The recipient a token stands for, or null when it doesn't (or no longer) grant access. */
    public static function verifiedEmail(Share $share, string $token): ?string
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return null;
        }
        [$encodedEmail, $expires, $signature] = $parts;

        if (!ctype_digit($expires) || ((int) $expires !== 0 && (int) $expires < time())) {
            return null;
        }

        $email = self::base64UrlDecode($encodedEmail);
        if ($email === null || !hash_equals(self::sign($share, $email, (int) $expires), $signature)) {
            return null;
        }

        return self::isRecipient($share, $email) ? $email : null;
    }

    private static function isRecipient(Share $share, string $email): bool
    {
        return $share->recipients()->where('email', self::normalize($email))->exists();
    }

    /**
     * Email a code to the address if it's one of the share's recipients.
     * Says nothing about whether it is, so the page can't be used to find
     * out who the recipients are.
     *
     * A new code doesn't replace one already sent: each stays good for
     * CODE_SECONDS, so someone asking for codes for a recipient's address
     * can't make the code in the recipient's inbox stop working.
     */
    public static function sendCode(Share $share, string $email): void
    {
        $email = self::normalize($email);

        $recipient = $share->recipients()->where('email', $email)->first();
        if (!$recipient) {
            return;
        }

        // A few codes an hour per address from each IP, and a cap per address
        // in all, so nobody can flood a recipient's inbox through this form
        // or use up the codes the recipient asks for themselves.
        $addressKey = 'share-access-send:' . $share->id . ':' . hash('sha256', $email);
        $ipKey = $addressKey . ':' . request()->ip();
        if (RateLimiter::tooManyAttempts($ipKey, self::SENDS_PER_ADDRESS_AND_IP)
            || RateLimiter::tooManyAttempts($addressKey, self::SENDS_PER_ADDRESS)) {
            return;
        }
        RateLimiter::hit($ipKey, self::SEND_DECAY_SECONDS);
        RateLimiter::hit($addressKey, self::SEND_DECAY_SECONDS);

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        Cache::lock(self::codeKey($share, $email) . ':lock', 5)->block(5, function () use ($share, $email, $code) {
            $codes = self::liveCodes($share, $email);
            $codes[] = ['hash' => self::hashCode($code), 'expires' => time() + self::CODE_SECONDS];
            Cache::put(self::codeKey($share, $email), $codes, self::CODE_SECONDS);
        });

        sendEmail::dispatch($email, shareAccessCodeMail::class, [
            'share' => $share,
            'recipient' => $recipient,
            'code' => $code,
        ]);
    }

    /**
     * Check a code. Returns a session token when it's right. Each try counts
     * before the code is compared, atomically, so parallel requests can't
     * get past CODE_ATTEMPTS wrong tries an hour for an address.
     */
    public static function checkCode(Share $share, string $email, string $code): ?string
    {
        $email = self::normalize($email);
        $codes = self::liveCodes($share, $email);
        if (!$codes) {
            return null;
        }

        $attemptsKey = self::codeKey($share, $email) . ':attempts';
        Cache::add($attemptsKey, 0, self::SEND_DECAY_SECONDS);
        if (Cache::increment($attemptsKey) > self::CODE_ATTEMPTS) {
            return null;
        }

        $hash = self::hashCode(trim($code));
        foreach ($codes as $entry) {
            if (hash_equals($entry['hash'], $hash)) {
                Cache::forget(self::codeKey($share, $email));
                Cache::forget($attemptsKey);

                return self::isRecipient($share, $email) ? self::sessionToken($share, $email) : null;
            }
        }

        return null;
    }

    /** @return array<int, array{hash: string, expires: int}> the codes sent to the address that are still good */
    private static function liveCodes(Share $share, string $email): array
    {
        $codes = Cache::get(self::codeKey($share, $email));

        return is_array($codes) ? array_values(array_filter($codes, fn ($entry) => is_array($entry) && ($entry['expires'] ?? 0) >= time())) : [];
    }

    private static function hashCode(string $code): string
    {
        return hash_hmac('sha256', $code, config('app.key'));
    }

    private static function token(Share $share, string $email, int $expires): string
    {
        return self::base64UrlEncode($email) . '.' . $expires . '.' . self::sign($share, $email, $expires);
    }

    private static function sign(Share $share, string $email, int $expires): string
    {
        return hash_hmac('sha256', 'share-recipient|' . $share->id . '|' . $email . '|' . $expires, config('app.key'));
    }

    private static function codeKey(Share $share, string $email): string
    {
        return 'share-access-code:' . $share->id . ':' . hash('sha256', $email);
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $value): ?string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
