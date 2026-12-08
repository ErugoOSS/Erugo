<?php
namespace App\Services;
use App\Models\ReverseShareInvite;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/** Shared web/native invite resolution and single-finalizer guard. */
class ReverseShareFinalization
{
    public function active(User $user, ?int $id = null)
    {
        return ReverseShareInvite::where('guest_user_id', $user->id)
            ->whereNull('completed_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at','>',now()))
            ->when($id !== null, fn ($q) => $q->whereKey($id))
            ->when(!$user->is_guest, fn ($q) => $q->whereNotNull('used_at')->whereRaw('LOWER(recipient_email) = ?', [strtolower($user->email)])->when($user->email_unconfirmed, fn ($q) => $q->whereRaw('1 = 0')));
    }

    public function uploadRate(User $user): int
    {
        $invites = $this->active($user)->get()->reject(fn ($i) => $i->isFinished());
        return (int) ($invites->map(fn ($i) => (int) $i->upload_speed_limit_kbps)->filter(fn ($v) => $v > 0)->min() ?? 0) * 125;
    }

    public function run(Request $request, User $user, callable $build, bool $native = false): mixed
    {
        $id = $request->filled('reverse_share_invite_id') ? $request->integer('reverse_share_invite_id') : null;
        if (!$user->is_guest && $id === null && (!$native || $request->exists('reverse_share_invite_id'))) return $build(null);
        $invites = $this->active($user, $id)->get()->reject(fn ($invite) => $invite->isFinished())->values();
        if ($invites->isEmpty()) {
            if (!$user->is_guest && $id === null) return $build(null);
            return response()->json(['status'=>'error','code'=>$user->is_guest && $id === null ? 'INVITE_ALREADY_USED' : 'INVALID_INVITE','message'=>'Reverse-share invitation is invalid, expired or no longer active'], $user->is_guest && $id === null ? 409 : 422);
        }
        if ($invites->count() !== 1) return response()->json(['status'=>'error','code'=>'INVITE_SELECTION_REQUIRED','message'=>'Multiple active invitations; specify reverse_share_invite_id.'],409);
        $invite = $invites->first();
        $result = $this->withInvite($user, $invite, $build);
        return $result ?? response()->json(['status'=>'error','code'=>'INVITE_ALREADY_USED','message'=>'A share is already being created or has been created from this invite'],409);
    }

    public function withInvite(User $user, ReverseShareInvite $invite, callable $build): mixed
    {
        $local = LocalUploadLock::acquire('invite:' . $invite->id);
        if (!$local) return null;
        // Retain maintainer's 10-minute compatibility lock; OS lock covers
        // longer finalization and automatically releases after worker death.
        $cache = Cache::lock('reverse-share-invite:' . $invite->id, 600);
        $acquired = false;
        try {
            if (!($acquired = $cache->get())) return null;
            $fresh = $this->active($user, $invite->id)->first();
            if (!$fresh || $fresh->isFinished()) return null;
            return $build($fresh);
        } finally {
            if ($acquired) $cache->release();
            LocalUploadLock::release($local);
        }
    }
}
