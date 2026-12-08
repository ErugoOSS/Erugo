<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use App\Models\Share;

/**
 * Shares are no longer zipped when they are uploaded: a zip is written as
 * it is downloaded (App\Services\ShareDownloads). Nothing dispatches this
 * job any more.
 *
 * The class is kept for one release because an instance can be upgraded
 * with these jobs still waiting in its queue, and a job whose class is gone
 * fails. All it does now is mark the share ready.
 */
class CreateShareZip implements ShouldQueue
{
  use Queueable;

  public function __construct(public Share $share)
  {
  }

  public function handle(): void
  {
    if (in_array($this->share->status, ['pending', 'failed'], true)) {
      $this->share->status = 'ready';
      $this->share->save();
    }

    EncryptShareFiles::afterFilesAdded($this->share->id);
  }
}
