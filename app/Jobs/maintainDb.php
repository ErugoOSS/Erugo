<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use App\Models\User;
use App\Models\UploadSession;
use App\Models\ChunkUpload;
use Illuminate\Support\Facades\Log;

class maintainDb implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public function __construct() {}

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        Log::info('Starting maintainDb job');

        //delete any chunks over 7 days old, these have probably been left by failed or aborted uploads
        Log::info('Deleting chunks over 7 days old: ' . ChunkUpload::where('created_at', '<', now()->subDays(7))->count() . ' chunks');
        ChunkUpload::where('created_at', '<', now()->subDays(7))->delete();

        //delete any upload sessions over 7 days old, these have probably been left by failed or aborted uploads
        Log::info('Deleting upload sessions over 7 days old: ' . UploadSession::where('created_at', '<', now()->subDays(7))->count() . ' sessions');
        UploadSession::where('created_at', '<', now()->subDays(7))->delete();

        //and their files. Files are moved out of storage/app/uploads (and
        //unpacked bundles out of storage/app/bundles) when a share is made,
        //so anything still there after 7 days was abandoned. Without this, a
        //user could keep uploading and never make a share.
        $olderThan = now()->subDays(7)->getTimestamp();
        $this->deleteAbandonedUploads(storage_path('app/uploads'), $olderThan);
        $this->deleteAbandonedUploads(storage_path('app/bundles'), $olderThan);

        //delete any guest users over 7 days old
        Log::info('Deleting guest users over 7 days old: ' . User::where('is_guest', true)->where('created_at', '<', now()->subDays(7))->count() . ' users');
        User::where('is_guest', true)->where('created_at', '<', now()->subDays(7))->delete();
    }

    private function deleteAbandonedUploads(string $dir, int $olderThan): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $deleted = 0;
        foreach (new \DirectoryIterator($dir) as $entry) {
            // Skip dotfiles such as .gitignore.
            if ($entry->isDot() || str_starts_with($entry->getFilename(), '.') || $entry->getMTime() >= $olderThan) {
                continue;
            }

            $path = $entry->getPathname();
            if ($entry->isDir() && !$entry->isLink()) {
                \Illuminate\Support\Facades\File::deleteDirectory($path);
            } else {
                @unlink($path);
            }
            $deleted++;
        }

        Log::info('Deleted abandoned uploads over 7 days old from ' . basename($dir) . ': ' . $deleted);
    }
}
