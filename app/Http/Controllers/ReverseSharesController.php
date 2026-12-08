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
    public function createInvite(Request $request)
    {
        return $this->createInviteFor($request, Auth::user());
    }

    public function createFromIntegration(Request $request)
    {
        $token = (string) config('services.convertx.token');
        $incoming = $request->header('X-Erugo-Api-Token') ?: $request->bearerToken();
        if ($token === '') return response()->json(['status' => 'error', 'message' => 'CONVERTX_INTEGRATION_TOKEN not configured on server'], 500);
        if (!$incoming || !hash_equals($token, $incoming)) return response()->json(['status' => 'error', 'message' => 'Unauthorized (invalid API token)'], 401);
        $id = config('services.convertx.user_id');
        $owner = $id ? User::find($id) : User::where(fn ($query) => $query->where('is_guest', false)->orWhereNull('is_guest'))->orderBy('id')->first();
        if (!$owner) return response()->json(['status' => 'error', 'message' => 'No user exists to own integration reverse shares'], 500);
        return $this->createInviteFor($request, $owner, true);
    }

    private function createInviteFor(Request $request, ?User $user, bool $integration = false)
    {
        if (!$user || $user->is_guest || $user->isRestricted() || !$user->active) {
            return response()->json(['status' => 'error', 'message' => 'You cannot send reverse share invites'], 403);
        }
        // Guests (people sent an invite) and restricted accounts can't send
        // invites of their own, or a guest could have Erugo email anyone a
        // message they wrote, and a restricted user could invite themselves
        // to get a normal share.

        $allowReverseShares = Setting::where('key', 'allow_reverse_shares')->first()?->value;
        $allowReverseShares = filter_var($allowReverseShares, FILTER_VALIDATE_BOOLEAN);

        if (!$allowReverseShares) {
            return response()->json([
                'status' => 'error',
                'message' => 'Reverse shares are not allowed'
            ], 400);
        }

        User::normalizeRequestEmail($request, 'recipient_email');

        $validator = Validator::make($request->all(), [
            'recipient_name' => ['required', 'string', 'max:255'],
            'recipient_email' => ['required', 'email', 'max:255'],
            'message' => ['nullable', 'string', 'max:5000'],
            'upload_speed_limit_kbps' => ['nullable', 'integer', 'min:0', 'max:1000000'],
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

        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized'
            ], 401);
        }

        // Check if recipient is an existing non-guest user
        $existingUser = User::whereRaw('LOWER(email) = ?', [$request->recipient_email])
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
            'expires_at' => $expiresAt,
            'upload_speed_limit_kbps' => $request->integer('upload_speed_limit_kbps') ?: null,
        ]);

        sendEmail::dispatch($request->recipient_email, reverseShareInviteMail::class, [
            'user' => $user,
            'invite' => $invite,
            'token' => $encryptedToken, // Will be null for existing users
            'isExistingUser' => $existingUser !== null
        ]);

        if ($integration) {
            return response()->json(['status' => 'success', 'message' => 'Reverse share invitation created', 'data' => ['invite' => [
                'id' => $invite->id,
                'recipient_email' => $invite->recipient_email,
                'recipient_name' => $invite->recipient_name,
                'upload_speed_limit_kbps' => (int) ($invite->upload_speed_limit_kbps ?? 0),
                'expires_at' => $invite->expires_at,
            ]]]);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'invite' => $invite
            ]
        ]);
    }

    /**
     * Return the exact accepted reverse invite that the uploader must attach
     * to share creation. The ID prevents ambiguity when several invites exist.
     */
    public function activeUploadSettings(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'invite_id' => ['nullable', 'integer', 'min:1'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'data' => ['errors' => $validator->errors()]
            ], 422);
        }

        $user = Auth::user();
        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized'
            ], 401);
        }

        $inviteQuery = ReverseShareInvite::where('guest_user_id', $user->id)
            ->when($request->filled('invite_id'), function ($query) use ($request) {
                $query->where('id', (int) $request->invite_id);
            })
            ->when(!$user->is_guest, fn ($query) => $query->whereNotNull('used_at'))
            ->whereNull('completed_at')
            ->where(function ($query) {
                $query->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            });

        if (!$user->is_guest) {
            $inviteQuery->whereRaw('LOWER(recipient_email) = ?', [strtolower($user->email)]);
        }

        if (!$user->is_guest && (!$request->filled('invite_id') || $user->email_unconfirmed)) {
            $inviteQuery->whereRaw('1 = 0');
        }

        $invite = $inviteQuery
            ->orderByDesc('used_at')
            ->orderByDesc('id')
            ->first();

        if ($invite?->isFinished()) $invite = null;

        // During an existing-user login, the uploader component can mount just
        // before accept-by-id writes guest_user_id/used_at. Signal it to retry.
        $pendingInvite = false;
        if ($invite === null && !$user->is_guest && !$user->email_unconfirmed && $request->filled('invite_id')) {
            $pendingInvite = ReverseShareInvite::where('id', (int) $request->invite_id)
                ->whereRaw('LOWER(recipient_email) = ?', [strtolower($user->email)])
                ->whereNull('guest_user_id')
                ->whereNull('used_at')
                ->whereNull('completed_at')
                ->where(function ($query) {
                    $query->whereNull('expires_at')
                        ->orWhere('expires_at', '>', now());
                })
                ->exists();
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'active' => $invite !== null,
                'pending_invite' => $pendingInvite,
                'invite_id' => $invite?->id,
                'upload_speed_limit_kbps' => (int) ($invite?->upload_speed_limit_kbps ?? 0),
            ]
        ]);
    }
}
