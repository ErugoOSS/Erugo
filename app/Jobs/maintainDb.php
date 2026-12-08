<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use App\Models\ChunkUpload;
use App\Services\PublicationJournal;
use App\Services\TemporaryUploadCleanup;
use Illuminate\Support\Facades\Log;

class maintainDb implements ShouldQueue
{
    use Queueable;

    public function __construct() {}

    public function handle(): void
    {
        Log::info('Starting maintainDb job');
        // Keep the upstream retention interval; recover before pruning.
        app(PublicationJournal::class)->recoverAll();
        ChunkUpload::where('created_at','<',now()->subDays(7))->delete();
        app(TemporaryUploadCleanup::class)->prune();
    }
}
