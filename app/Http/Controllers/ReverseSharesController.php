<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Auth;
use App\Models\User;
use App\Models\ReverseShareInvite;
use App\Support\ReverseShareInviteToken;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use App\Jobs\sendEmail;
use App\Mail\reverseShareInviteMail;
use App\Models\Setting;


class ReverseSharesController extends Controller
{
    private const LIST_LIMIT = 200;

    public function createInvite(Request $request)
    {
        // Guests (people sent an invite) and restricted accounts can't send
        // invites of their own, or a guest could have Erugo email anyone a
        // message they wrote, and a restricted user could invite themselves
        // to get a normal share.
        $user = Auth::user();
        if (!$user || $user->is_guest || $user->isRestricted()) {
            return response()->json([
                'status' => 'error',
                'message' => 'You cannot send reverse share invites'
            ], 403);
        }

        $allowReverseShares = Setting::where('key', 'allow_reverse_shares')->first()->value;
        $allowReverseShares = filter_var($allowReverseShares, FILTER_VALIDATE_BOOLEAN);

        if (!$allowReverseShares) {
            return response()->json([
                'status' => 'error',
                'message' => 'Reverse shares are not allowed'
            ], 400);
        }

        $request->merge(['recipient_email' => strtolower(trim($request->recipient_email ?? ''))]);

        $validator = Validator::make($request->all(), [
            'recipient_name' => ['required', 'string', 'max:255'],
            'recipient_email' => ['required', 'email', 'max:255']
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'data' => [
                    'errors' => $validator->errors()
                ]
            ], 422);
        }

        $user = Auth::user();

        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized'
            ], 401);
        }

        // Check if recipient is an existing non-guest user
        $existingUser = User::where('email', $request->recipient_email)
            ->where(function ($query) {
                $query->where('is_guest', false)
                    ->orWhereNull('is_guest');
            })
            ->first();

        $encryptedToken = null;
        $expiresAt = now()->addDays(7);
        $guestUserId = null;

        if ($existingUser) {
            // Existing user - no token, no guest user
            // They will need to log in with their credentials
            $guestUserId = null;
        } else {
            // Create a guest user for the invite
            $guestUser = User::createAccount([
                'name' => $request->recipient_name,
                'email' => Str::random(20), //we don't need a real email for the guest user
                'password' => Hash::make(Str::random(20)), //set a random password so the user can't login
            ], [
                'is_guest' => true,
                'password_set' => false,
            ]);
            $guestUserId = $guestUser->id;

            // Generate a token only for guest users
            $encryptedToken = ReverseShareInviteToken::issue($guestUser, $expiresAt);
        }

        $invite = ReverseShareInvite::create([
            'user_id' => $user->id,
            'guest_user_id' => $guestUserId,
            'recipient_name' => $request->recipient_name,
            'recipient_email' => $request->recipient_email,
            'message' => $request->message,
            'expires_at' => $expiresAt
        ]);

        sendEmail::dispatch($request->recipient_email, reverseShareInviteMail::class, [
            'user' => $user,
            'invite' => $invite,
            'token' => $encryptedToken, // Will be null for existing users
            'isExistingUser' => $existingUser !== null
        ]);

        return response()->json([
            'status' => 'success',
            'data' => [
                'invite' => $invite
            ]
        ]);
    }

    /**
     * The invites the signed-in user sent, newest first, with where each one
     * stands and the share it produced. Shows the 200 latest.
     */
    public function index()
    {
        $user = Auth::user();
        if (!$user || $user->is_guest) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized'
            ], 401);
        }

        $query = ReverseShareInvite::where('user_id', $user->id);
        $invites = (clone $query)
            // Count the files in the same query: Share::file_count would ask once per row.
            ->with(['share' => fn ($q) => $q->select('id', 'invite_id', 'long_id', 'name', 'size')->withCount('files')])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::LIST_LIMIT)
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => [
                'total' => $invites->count() < self::LIST_LIMIT ? $invites->count() : $query->count(),
                'invites' => $invites->map(fn (ReverseShareInvite $invite) => $this->formatInvite($invite)),
            ]
        ]);
    }

    /**
     * Withdraw an invite the signed-in user sent. Once files have arrived there
     * is nothing to withdraw: the share is managed like any other.
     */
    public function revoke($inviteId)
    {
        $user = Auth::user();
        if (!$user || $user->is_guest) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized'
            ], 401);
        }

        $invite = ReverseShareInvite::where('id', $inviteId)->where('user_id', $user->id)->first();
        if (!$invite) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invite not found'
            ], 404);
        }

        if ($invite->isFinished()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Files have already been uploaded for this invite'
            ], 409);
        }

        if (!$invite->isRevoked() && !$invite->revoke()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Files are being uploaded for this invite right now'
            ], 409);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Invite revoked',
            'data' => [
                // Files would have stopped the revoke above, so there is no share.
                'invite' => $this->formatInvite($invite->setRelation('share', null))
            ]
        ]);
    }

    private function formatInvite(ReverseShareInvite $invite): array
    {
        $share = $invite->share;

        return [
            'id' => $invite->id,
            'recipient_name' => $invite->recipient_name,
            'recipient_email' => $invite->recipient_email,
            'message' => $invite->message,
            'created_at' => $invite->created_at,
            'expires_at' => $invite->expires_at,
            'used_at' => $invite->used_at,
            'completed_at' => $invite->completed_at,
            'revoked_at' => $invite->revoked_at,
            'status' => $invite->status(),
            'share' => $share ? [
                'id' => $share->id,
                'long_id' => $share->long_id,
                'name' => $share->name,
                'file_count' => $share->files_count ?? $share->file_count,
                'size' => $share->size,
            ] : null,
        ];
    }
}
