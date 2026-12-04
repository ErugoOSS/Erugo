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
    return $this->isCompleted() || Share::where('invite_id', $this->id)->exists();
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

    $lock = Cache::lock('reverse-share-invite:' . $invite->id, 600);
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
