<?php

namespace App\Services;

use App\Models\File;
use App\Models\Share;
use App\Models\UploadSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Prepared record is committed BEFORE filesystem changes. The state transition
 * to committed is part of the very same transaction as share publication. */
final class PublicationJournal
{
    public function __construct(private PublicationFilesystem $fs) {}

    public static function protectsUpload(string $id): bool
    {
        return DB::table('upload_publication_uploads')->where('upload_id', $id)->exists();
    }

    public static function protectsUser(int $id): bool
    {
        return DB::table('upload_publications')->where('user_id', $id)->exists();
    }

    /** SQLite's upstream WAL synchronous=NORMAL is fine for ordinary requests,
     * but this cross-resource protocol needs the journal and commit durable. */
    public function durable(callable $action): mixed
    {
        $db = DB::connection();
        if ($db->getDriverName() !== 'sqlite' || $db->transactionLevel() > 0) return $action();
        $old = (int) $db->selectOne('PRAGMA synchronous')->synchronous;
        $db->statement('PRAGMA synchronous = FULL');
        try { return $action(); }
        finally { $db->statement('PRAGMA synchronous = ' . $old); }
    }

    public function prepare(int $userId, array $plan): string
    {
        $id = bin2hex(random_bytes(16));
        DB::transaction(function () use ($id, $userId, $plan) {
            DB::table('upload_publications')->insert(['id'=>$id, 'user_id'=>$userId, 'state'=>'prepared', 'directory_owned'=>false, 'plan'=>json_encode($plan, JSON_THROW_ON_ERROR), 'created_at'=>now(), 'updated_at'=>now()]);
            foreach ($plan['sessions'] as $session) {
                DB::table('upload_publication_uploads')->insert(['upload_id'=>$session['upload_id'], 'publication_id'=>$id]);
            }
        });
        return $id;
    }

    public function markDirectoryOwned(string $id): void
    {
        if (DB::table('upload_publications')->where('id',$id)->where('state','prepared')->update(['directory_owned'=>true,'updated_at'=>now()]) !== 1) throw new \RuntimeException('Publication directory reservation changed');
    }

    public function markCommitted(string $id, int $shareId): void
    {
        if (DB::table('upload_publications')->where('id',$id)->where('state','prepared')->where('directory_owned',true)->update(['state'=>'committed','share_id'=>$shareId,'updated_at'=>now()]) !== 1) {
            throw new \RuntimeException('Publication journal changed');
        }
    }

    private function forget(string $id): void
    {
        DB::transaction(function () use ($id) {
            DB::table('upload_publication_uploads')->where('publication_id',$id)->delete();
            DB::table('upload_publications')->where('id',$id)->delete();
        });
    }

    /** Caller holds the user and all upload locks. Re-read state from DB,
     * including after a commit exception. Never undo a committed share. */
    public function recover(string $id): string
    {
        $row = DB::table('upload_publications')->where('id',$id)->first();
        if (!$row) return 'absent';
        $plan = json_decode($row->plan, true, 512, JSON_THROW_ON_ERROR);
        if ($row->state === 'prepared') {
            // Before the ownership flag is durable, no move can have started.
            // A failed exclusive mkdir may belong to a different request.
            // Never remove that directory; at worst leave an empty directory.
            if (!$row->directory_owned) {
                foreach ($plan['entries'] as $entry) {
                    if ($this->fs->identity($entry['source']) !== $entry['identity']) throw new \RuntimeException('Unstarted publication source changed');
                }
                $this->forget($id);
                return 'restored';
            }
            // No share should exist yet. If DB metadata changed out of band,
            // preserve every remaining byte and require an operator to inspect.
            if (Share::where('path', substr($plan['directory'], strlen('shares/')))->exists()) throw new \RuntimeException('Prepared journal conflicts with a share');
            foreach ($plan['sessions'] as $session) {
                if (!UploadSession::whereKey($session['id'])->where('user_id',$row->user_id)->where('upload_id',$session['upload_id'])->where('status','complete')->exists()) throw new \RuntimeException('Prepared publication session changed');
            }
            foreach ($plan['entries'] as $entry) {
                if (!File::whereKey($entry['file_id'])->whereNull('share_id')->where('temp_path',$entry['source'])->exists()) throw new \RuntimeException('Prepared publication file ownership changed');
            }
            foreach (array_reverse($plan['entries']) as $entry) $this->fs->restore($entry);
            $this->fs->removeEmptyTree($plan['directory']);
            if ($this->fs->exists($plan['directory'])) throw new \RuntimeException('Unexpected files remain in unpublished directory');
            $this->forget($id);
            return 'restored';
        }
        if ($row->state !== 'committed') throw new \RuntimeException('Unknown publication journal state');
        // The atomic database marker is authoritative even if a published
        // share was subsequently deleted or a file was replaced. Never touch
        // a committed destination. Only remove the old tus metadata and empty
        // bundle directories, and only if the original sessions are gone.
        foreach ($plan['sessions'] as $session) {
            if (UploadSession::where('upload_id',$session['upload_id'])->exists()) throw new \RuntimeException('Committed publication has an unexpected upload session');
            $prefix = 'uploads/' . $session['upload_id'];
            if ($this->fs->exists($prefix)) throw new \RuntimeException('Unexpected upload bytes after committed publication');
            $this->fs->removeMetadata($prefix . '.info');
            if ($session['is_bundle']) $this->fs->removeEmptyTree($prefix . '_extracted');
        }
        $this->forget($id);
        return 'committed';
    }

    /** Recovery after worker death, before reusing a user's upload IDs. */
    public function recoverUser(int $userId): array
    {
        $results = ['restored'=>0,'committed'=>0,'busy'=>0,'errors'=>0];
        foreach (DB::table('upload_publications')->where('user_id',$userId)->orderBy('created_at')->get() as $row) {
            $locks = [];
            try {
                $ids = DB::table('upload_publication_uploads')->where('publication_id',$row->id)->orderBy('upload_id')->pluck('upload_id');
                foreach ($ids as $uploadId) {
                    $lock = LocalUploadLock::acquire('upload:' . $uploadId);
                    if (!$lock) { $results['busy']++; continue 2; }
                    $locks[] = $lock;
                }
                $result = $this->durable(fn () => $this->recover($row->id));
                if (isset($results[$result])) $results[$result]++;
                Log::info('Upload publication recovery', ['result'=>$result]);
            } catch (\Throwable $e) {
                $results['errors']++;
                Log::error('Upload publication recovery deferred', ['error'=>$e->getMessage()]);
            } finally { foreach ($locks as $lock) LocalUploadLock::release($lock); }
        }
        return $results;
    }

    public function recoverAll(): array
    {
        $results = ['restored'=>0,'committed'=>0,'busy'=>0,'errors'=>0];
        foreach (DB::table('upload_publications')->distinct()->pluck('user_id') as $id) {
            $lock = LocalUploadLock::acquire('user:' . $id);
            if (!$lock) { $results['busy']++; continue; }
            try {
                foreach ($this->recoverUser((int)$id) as $key=>$count) $results[$key] += $count;
            } finally { LocalUploadLock::release($lock); }
        }
        return $results;
    }
}
