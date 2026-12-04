<?php

namespace App\Support;

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;

class ReverseShareInviteToken
{
    /**
     * Make the encrypted token that goes in a guest's invite email.
     *
     * It lasts as long as the invite. With the normal access token lifetime
     * the link stopped working after an hour, while the email said 7 days.
     */
    public static function issue(User $guest, CarbonInterface $expiresAt): string
    {
        $minutes = max(1, (int) ceil(now()->diffInMinutes($expiresAt, true)));

        // setTTL changes the JWT factory for the rest of the request, so put it back.
        // It's marked as a guest token so the refresh endpoints don't take it
        // as a refresh token.
        $token = Auth::setTTL($minutes)->claims(['typ' => 'guest'])->tokenById($guest->id);
        Auth::setTTL((int) config('jwt.ttl'));
        Auth::claims([]);

        return Crypt::encryptString($token);
    }
}
