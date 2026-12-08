<?php

namespace App\Services;

use App\Models\File;
use App\Models\UploadSession;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\File as Filesystem;

/** Seven-day retention, with the same locks as publication and tus writes.
 * Only temporary upload paths are eligible. Unknown names are left alone. */
final class TemporaryUploadCleanup
{
    private function validId(string $id): bool { return (bool)preg_match('/^[a-zA-Z0-9-]{1,128}$/D', $id); }

    private function paths(string $id): array
    {
        $root = storage_path('app/uploads');
        return [$root.'/'.$id, $root.'/'.$id.'.info', $root.'/'.$id.'_extracted'];
    }

    private function matchingFiles(string $id)
    {
        $prefix = 'uploads/' . $id;
        return File::whereNotNull('temp_path')->where('temp_path','like',$prefix.'%')->get()->filter(fn ($file) => $file->temp_path === $prefix || str_starts_with($file->temp_path,$prefix.'_extracted/'));
    }

    private function oldPaths(array $paths, int $cutoff): bool
    {
        foreach ($paths as $path) {
            clearstatcache(true,$path);
            if (is_link($path)) return false;
            if (file_exists($path) && (filemtime($path) === false || filemtime($path) >= $cutoff)) return false;
        }
        return true;
    }

    /** Called with user lock, or for an orphan with no session. The upload
     * lock also covers DELETE, PATCH and final concatenation at the proxy. */
    private function remove(string $id, ?UploadSession $session, ?int $cutoff): bool
    {
        if (!$this->validId($id)) return false;
        $root = storage_path('app/uploads');
        if (is_link($root)) return false;
        $lock = LocalUploadLock::acquire('upload:' . $id);
        if (!$lock) return false;
        $scanLocks = [];
        try {
            if (PublicationJournal::protectsUpload($id)) return false;
            $fresh = UploadSession::where('upload_id',$id)->first();
            if ($session ? (!$fresh || $fresh->id !== $session->id || $fresh->user_id !== $session->user_id) : (bool)$fresh) return false;
            if ($fresh && PublicationJournal::protectsUser((int)$fresh->user_id)) return false;
            if ($cutoff !== null && $fresh && ($fresh->created_at->getTimestamp() >= $cutoff || ($fresh->updated_at && $fresh->updated_at->getTimestamp() >= $cutoff))) return false;
            $paths = $this->paths($id);
            if ($cutoff !== null && !$this->oldPaths($paths,$cutoff)) return false;
            foreach ($paths as $path) if (is_link($path)) return false;
            $files = $this->matchingFiles($id);
            $linkedIds = $fresh ? ($fresh->is_bundle ? $fresh->getBundleFileIdsArray() : array_filter([$fresh->file_id])) : [];
            // A stale session pointing at a finalized or unrelated file must
            // never result in deletion. Missing file records are okay.
            foreach ($linkedIds as $fileId) {
                $linked = File::find($fileId);
                if ($linked && ($linked->share_id !== null || !$files->contains('id',$linked->id))) return false;
            }
            foreach ($files as $file) {
                if ($file->share_id !== null) return false;
                if ($cutoff !== null && $file->created_at && $file->created_at->getTimestamp() >= $cutoff) return false;
                $scan = LocalUploadLock::acquire('scan:' . $file->id);
                if (!$scan) return false;
                $scanLocks[] = $scan;
                if (!File::whereKey($file->id)->whereNull('share_id')->where('temp_path',$file->temp_path)->exists()) return false;
            }
            // Nothing is published or moved out from under a held lock. If
            // interrupted, the session remains and the next cleanup retries.
            foreach ($paths as $path) {
                if (is_dir($path)) {
                    if (!Filesystem::deleteDirectory($path)) return false;
                } elseif (file_exists($path) && !@unlink($path)) return false;
            }
            DB::transaction(function () use ($files,$fresh) {
                foreach ($files as $file) File::whereKey($file->id)->whereNull('share_id')->where('temp_path',$file->temp_path)->delete();
                if ($fresh) $fresh->delete();
            });
            return true;
        } finally {
            foreach ($scanLocks as $scan) LocalUploadLock::release($scan);
            LocalUploadLock::release($lock);
        }
    }

    public function cancelUnderUserLock(UploadSession $session): bool
    {
        return $this->remove($session->upload_id,$session,null);
    }

    public function prune(): array
    {
        $cutoff = now()->subDays(7);
        $time = $cutoff->getTimestamp();
        $counts = ['sessions_removed'=>0,'orphan_groups_removed'=>0,'guests_removed'=>0,'deferred'=>0];
        UploadSession::where('created_at','<',$cutoff)->where('updated_at','<',$cutoff)->chunkById(100,function ($sessions) use ($time,&$counts) {
            foreach ($sessions as $session) {
                $lock = LocalUploadLock::acquire('user:' . $session->user_id);
                if (!$lock) { $counts['deferred']++; continue; }
                try {
                    if ($this->remove($session->upload_id,$session,$time)) $counts['sessions_removed']++;
                    else $counts['deferred']++;
                } catch (\Throwable $e) { $counts['deferred']++; Log::warning('Temporary upload cleanup deferred',['error'=>$e->getMessage()]); }
                finally { LocalUploadLock::release($lock); }
            }
        });
        $dir = storage_path('app/uploads');
        if (is_dir($dir) && !is_link($dir)) {
            $ids = [];
            // Cancelled uploads can leave only a DB record (no .info/bytes).
            // Include their exact, recognized IDs in the same locked cleanup.
            File::whereNull('share_id')->whereNotNull('temp_path')->where('created_at','<',$cutoff)->chunkById(100,function ($files) use (&$ids) {
                foreach ($files as $file) {
                    if (preg_match('/^uploads\/([a-zA-Z0-9-]{1,128})(?:_extracted\/|$)/D',$file->temp_path,$matches)) $ids[$matches[1]] = true;
                }
            });
            foreach (new \FilesystemIterator($dir, \FilesystemIterator::SKIP_DOTS) as $entry) {
                if ($entry->getMTime() >= $time) continue;
                $name = $entry->getFilename();
                if (preg_match('/^([a-f0-9]{1,128})(?:\.info|_extracted)?$/iD',$name,$matches)) $ids[$matches[1]] = true;
                // Synchronous ConvertX has no resumable session. Its failed
                // scanner requests retain bytes with this unique prefix.
                elseif (preg_match('/^convertx-[a-f0-9-]{36}$/iD',$name) && !$entry->isLink() && $entry->isFile()) {
                    if (@unlink($entry->getPathname())) $counts['orphan_groups_removed']++;
                }
            }
            foreach (array_keys($ids) as $id) {
                try {
                    if (UploadSession::where('upload_id',$id)->exists()) continue;
                    if ($this->remove((string)$id,null,$time)) $counts['orphan_groups_removed']++;
                    else $counts['deferred']++;
                } catch (\Throwable $e) { $counts['deferred']++; Log::warning('Orphan upload cleanup deferred',['error'=>$e->getMessage()]); }
            }
        }
        // Never cascade-delete guest upload sessions while transfer, scanning,
        // finalization or recovery still owns them.
        User::where('is_guest',true)->where('created_at','<',$cutoff)->chunkById(100,function ($users) use (&$counts) {
            foreach ($users as $user) {
                $lock = LocalUploadLock::acquire('user:' . $user->id);
                if (!$lock) continue;
                try {
                    if (!PublicationJournal::protectsUser($user->id) && !UploadSession::where('user_id',$user->id)->exists()) {
                        $counts['guests_removed'] += User::whereKey($user->id)->where('is_guest',true)->delete();
                    }
                } finally { LocalUploadLock::release($lock); }
            }
        });
        Log::info('Temporary upload retention cleanup',$counts);
        return $counts;
    }
}
