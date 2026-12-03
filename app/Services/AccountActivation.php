<?php

namespace App\Services;

use App\Jobs\sendEmail;
use App\Mail\emailVerificationMail;
use App\Models\User;
use Carbon\Carbon;

/**
 * Self-registered accounts start inactive until the owner enters the code
 * from their verification email. Older versions let unverified accounts log
 * in anyway, so after upgrading some people found themselves locked out with
 * no code to hand. Admins can activate those accounts or send a new code.
 */
class AccountActivation
{
    /**
     * Activate an account by hand. Counts as verifying its email.
     */
    public static function activate(User $user): void
    {
        $user->active = true;
        $user->email_verified_at = $user->email_verified_at ?? Carbon::now();
        $user->email_verification_code = null;
        $user->email_verification_code_expires_at = null;
        $user->save();
    }

    /**
     * Email the owner a new verification code. They enter it after logging in
     * with their password, or on the screen shown right after registering.
     */
    public static function sendCode(User $user): void
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        $user->email_verification_code = $code;
        $user->email_verification_code_expires_at = Carbon::now()->addMinutes(15);
        $user->save();

        sendEmail::dispatch($user->email, emailVerificationMail::class, ['code' => $code, 'user' => $user]);
    }

    /**
     * Whether a login refused for an inactive account should send the person
     * to the verification code screen: the account never verified its email.
     */
    public static function awaitingVerification(User $user): bool
    {
        return !$user->active && $user->email_verified_at === null;
    }
}
