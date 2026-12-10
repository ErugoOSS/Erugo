<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class ReverseShareInvite extends Model
{
  protected $fillable = [
    'user_id',
    'guest_user_id',
    'recipient_name',
    'recipient_email',
    'message',
    'expires_at',
    'completed_at'
  ];

  protected $casts = [
    'used_at' => 'datetime',
    'completed_at' => 'datetime',
    'expires_at' => 'datetime',
    'revoked_at' => 'datetime',
  ];

  public function user()
  {
    return $this->belongsTo(User::class);
  }

  public function guestUser()
  {
    return $this->belongsTo(User::class, 'guest_user_id');
  }

  public function isExpired()
  {
    return $this->expires_at && now()->gt($this->expires_at);
  }

  public function isRevoked(): bool
  {
    return $this->revoked_at !== null;
  }

  /** The share the recipient uploaded, if any. */
  public function share()
  {
    return $this->hasOne(Share::class, 'invite_id');
  }

  /**
   * Where the invite stands, for the sender's list: completed (files arrived),
   * revoked, expired, opened (the link was used, nothing uploaded yet) or open.
   */
  public function status(): string
  {
    if ($this->isFinished()) {
      return 'completed';
    }
    if ($this->isRevoked()) {
      return 'revoked';
    }
    if ($this->isExpired()) {
      return 'expired';
    }

    return $this->used_at ? 'opened' : 'open';
  }

  /**
   * Withdraw the invite: the accept paths refuse it from now on. False when
   * files have arrived or are being turned into a share right now. A guest
   * account made for it is deleted, so tokens already issued stop working,
   * and an existing user who accepted it uploads as themselves again.
   */
  public function revoke(): bool
  {
    // buildGuestShare holds this lock while it turns the guest's upload into
    // a share. Waiting for it, or going ahead without it, could tell the
    // sender the request is withdrawn and then deliver the files anyway.
    $lock = Cache::lock(self::lockKey($this->id), 600);
    if (!$lock->get()) {
      return false;
    }

    try {
      $this->refresh();
      if ($this->isFinished()) {
        return false;
      }

      $guestId = $this->guest_user_id;
      $this->revoked_at = $this->revoked_at ?? now();
      $this->guest_user_id = null;
      $this->save();

      if ($guestId) {
        User::where('id', $guestId)->where('is_guest', true)->delete();
      }

      return true;
    } finally {
      $lock->release();
    }
  }

  private static function lockKey(int $inviteId): string
  {
    return 'reverse-share-invite:' . $inviteId;
  }

  public function markAsUsed()
  {
    $this->used_at = now();
    $this->save();
  }

  public function isUsed()
  {
    return $this->used_at !== null;
  }

  public function isCompleted()
  {
    return $this->completed_at !== null;
  }

  public function markAsCompleted()
  {
    $this->completed_at = now();
    $this->save();
  }

  /**
   * True once a share has been uploaded against this invite. Opening the
   * invite link doesn't count, so a guest whose upload failed can try again.
   * Older guest invites never had completed_at set, hence the share check.
   */
  public function isFinished(): bool
  {
    if ($this->isCompleted()) {
      return true;
    }
    // A list that eager-loaded the share needn't ask again for every invite.
    return $this->relationLoaded('share')
      ? $this->share !== null
      : Share::where('invite_id', $this->id)->exists();
  }

  /**
   * Called when the guest's upload has created the share.
   */
  public function finishGuestUpload(): void
  {
    $this->used_at = $this->used_at ?? now();
    $this->completed_at = now();
    $this->guest_user_id = null;
    $this->save();
  }

  /**
   * Run $build with the guest's open invite, holding a lock on it so only one
   * request can turn it into a share. Requests sent together (a double click,
   * several tabs) can all get past authentication before the first one
   * deletes the guest, and the others must stop before they create anything
   * (issue #322). Returns null without calling $build if the invite is
   * already finished or another request holds it.
   */
  public static function buildGuestShare(User $guest, callable $build): mixed
  {
    $invite = $guest->invite;
    if (!$invite || $invite->completed_at) {
      return null;
    }

    $lock = Cache::lock(self::lockKey($invite->id), 600);
    if (!$lock->get()) {
      return null;
    }

    try {
      // Another request may have finished between reading the invite and taking the lock.
      $invite->refresh();
      if ($invite->completed_at || (int) $invite->guest_user_id !== (int) $guest->id) {
        return null;
      }

      return $build($invite);
    } finally {
      $lock->release();
    }
  }
}
