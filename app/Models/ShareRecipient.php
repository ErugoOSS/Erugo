<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Someone a share was sent to. When the share's require_email flag is on,
 * only these addresses can download it.
 */
class ShareRecipient extends Model
{
  protected $fillable = [
    'share_id',
    'email',
    'name',
  ];

  public function share()
  {
    return $this->belongsTo(Share::class);
  }
}
