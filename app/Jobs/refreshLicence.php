<?php

namespace App\Jobs;

use App\Services\LicenceService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Fetches a fresh Pro app licence from erugo.app when one is due. Runs every
 * hour, but only calls out when a licence key is saved and the time erugo.app
 * asked us to wait has passed (a day, normally).
 */
class refreshLicence implements ShouldQueue
{
  use Queueable;

  // A failed fetch is retried by the next hourly run, not by the queue.
  public $tries = 1;

  public function handle(LicenceService $licence): void
  {
    $licence->refreshIfDue();
  }
}
