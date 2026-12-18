<?php

namespace App\Services;

use App\Models\ReverseShareInvite;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * Pending reverse-share invites are sent to an email address and held by a
 * guest account. When a real account is made for that address, the invites
 * move to it and the guest account goes.
 *
 * Only do this once the account has shown it owns the address (a verified
 * email, an admin-made account, or an SSO email the provider verified).
 * Doing it at self-registration let anyone register someone else's address
 * and break the invite link that person had been sent.
 */
class InviteTransfer
{
    public static function toUser(User $user): void
    {
        try {
            // A withdrawn invite stays withdrawn: it doesn't follow the address.
            $invites = ReverseShareInvite::where('recipient_email', $user->email)->whereNull('revoked_at')->get();
            foreach ($invites as $invite) {
                $guest = $invite->guestUser;

                // Point the invite at the real account first. The invite's
                // foreign key won't let the guest go while it points there.
                $invite->guest_user_id = $user->id;
                $invite->save();

                if ($guest && $guest->is_guest && $guest->id !== $user->id
                    && !ReverseShareInvite::where('guest_user_id', $guest->id)->exists()) {
                    $guest->delete();
                }
            }
        } catch (\Exception $e) {
            Log::warning('Failed to move reverse share invites to user ' . $user->id . ': ' . $e->getMessage());
        }
    }
}
