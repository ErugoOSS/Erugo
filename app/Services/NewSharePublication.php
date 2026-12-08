<?php

namespace App\Services;

use App\Models\File;
use App\Models\Share;
use App\Models\UploadSession;
use App\Models\User;
use App\Models\ReverseShareInvite;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** The web and native callers hold the user and tus upload locks. Keep the
 * maintainer's rename-based storage efficiency, with a durable undo journal. */
class NewSharePublication
{
    public function __construct(private PublicationFilesystem $fs, private PublicationJournal $journal) {}

    public function publish(array $attributes, User $user, ?ReverseShareInvite $invite, Collection $files, Collection $sessions, callable $folder): Share
    {
        return $this->journal->durable(function () use ($attributes, $user, $invite, $files, $sessions, $folder) {
            if (PublicationJournal::protectsUser($user->id)) throw new \RuntimeException('Previous upload publication requires recovery');
            $directory = 'shares/' . $attributes['path'];
            if ($attributes['path'] !== $user->id . '/' . $attributes['long_id'] || str_contains($attributes['long_id'], '/')) throw new \RuntimeException('Invalid share directory');
            if ($this->fs->exists($directory)) throw new \RuntimeException('Share directory already exists');
            $plan = ['directory'=>$directory, 'entries'=>[], 'sessions'=>[]];
            $owners = [];
            foreach ($sessions as $session) {
                if (!preg_match('/^[a-zA-Z0-9-]{1,128}$/D', $session->upload_id)) throw new \RuntimeException('Invalid publication upload ID');
                $plan['sessions'][] = ['id'=>$session->id, 'upload_id'=>$session->upload_id, 'is_bundle'=>(bool)$session->is_bundle];
                foreach ($session->is_bundle ? $session->getBundleFileIdsArray() : [$session->file_id] as $fileId) {
                    if (isset($owners[$fileId])) throw new \RuntimeException('Duplicate publication file');
                    $owners[$fileId] = $session;
                }
            }
            $targets = [];
            foreach ($files as $file) {
                $session = $owners[$file->id] ?? null;
                if (!$session || $file->share_id !== null || !$file->temp_path) throw new \RuntimeException('Invalid publication ownership');
                $prefix = 'uploads/' . $session->upload_id;
                if ($session->is_bundle ? !str_starts_with($file->temp_path, $prefix . '_extracted/') : $file->temp_path !== $prefix) throw new \RuntimeException('Upload path does not match session');
                $identity = $this->fs->identity($file->temp_path);
                if ($identity['size'] !== (int)$file->size) throw new \RuntimeException('Temporary file size changed');
                $relative = trim($folder($file), '/');
                $destination = $directory . ($relative === '' ? '' : '/' . $relative);
                $name = $file->name;
                if ($name === '' || $name === '.' || $name === '..' || str_contains($name,'/') || str_contains($name, "\\")) throw new \RuntimeException('Invalid filename');
                // Preserve r5's collision naming without actually creating a copy.
                if (isset($targets[$destination . '/' . $name])) {
                    $ext = pathinfo($name, PATHINFO_EXTENSION);
                    $stem = pathinfo($name, PATHINFO_FILENAME);
                    for ($i=2; ; $i++) {
                        $suffix = '_' . $i . ($ext === '' ? '' : '.' . $ext);
                        $name = substr($stem, 0, max(1,255-strlen($suffix))) . $suffix;
                        if (!isset($targets[$destination . '/' . $name])) break;
                    }
                }
                $target = $destination . '/' . $name;
                $this->fs->path($target);
                $targets[$target] = true;
                $plan['entries'][] = ['file_id'=>$file->id,'source'=>$file->temp_path,'target'=>$target,'relative'=>$relative,'name'=>$name,'identity'=>$identity];
            }
            if (!$plan['entries'] || count($plan['entries']) !== count($owners)) throw new \RuntimeException('Incomplete publication plan');
            foreach (array_keys($targets) as $target) {
                for ($parent = dirname($target); $parent !== $directory; $parent = dirname($parent)) {
                    if (isset($targets[$parent])) throw new \RuntimeException('A filename conflicts with an upload folder');
                }
            }
            // Commit intent before the first mkdir/rename. SQLite durability is
            // elevated for this protocol only; no global DB settings changed.
            $id = $this->journal->prepare($user->id, $plan);
            try {
                $this->fs->prepareDirectory($directory);
                $this->journal->markDirectoryOwned($id);
                foreach ($plan['entries'] as $entry) $this->fs->move($entry['source'], $entry['target'], $entry['identity']);
                $share = DB::transaction(function () use ($attributes, $user, $invite, $plan, $sessions, $id) {
                    foreach ($sessions as $session) {
                        if (!UploadSession::whereKey($session->id)->where('user_id',$user->id)->where('status','complete')->exists()) throw new \RuntimeException('Upload session changed');
                    }
                    if ($invite) {
                        $fresh = app(ReverseShareFinalization::class)->active($user,$invite->id)->first();
                        if (!$fresh || $fresh->isFinished()) throw new \RuntimeException('Invitation no longer active');
                    }
                    $share = new Share($attributes);
                    $share->public = !($user->is_guest && $invite);
                    $share->invite_id = $invite?->id;
                    if ($user->is_guest && $invite) $share->user_id = null;
                    $share->save();
                    foreach ($plan['entries'] as $entry) {
                        $updated = File::whereKey($entry['file_id'])->whereNull('share_id')->where('temp_path',$entry['source'])->update(['share_id'=>$share->id,'full_path'=>$entry['relative'],'name'=>$entry['name'],'temp_path'=>null]);
                        if ($updated !== 1) throw new \RuntimeException('Upload already finalized');
                    }
                    foreach ($sessions as $session) $session->delete();
                    if ($invite) {
                        if ($user->is_guest) $invite->finishGuestUpload();
                        else { $invite->completed_at=now(); $invite->guest_user_id=null; $invite->save(); }
                    }
                    $this->journal->markCommitted($id, $share->id);
                    return $share;
                });
            } catch (\Throwable $e) {
                // Re-read durable state rather than assume that a failed commit
                // response means the transaction did not commit.
                try {
                    $committed = DB::table('upload_publications')->where('id',$id)->where('state','committed')->first();
                    if ($committed && ($share = Share::find($committed->share_id))) {
                        try { $this->journal->recover($id); } catch (\Throwable $cleanup) { Log::warning('Committed upload publication cleanup deferred'); }
                        return $share;
                    }
                    $this->journal->recover($id);
                }
                catch (\Throwable $recovery) { Log::error('Upload publication recovery deferred', ['error'=>$recovery->getMessage()]); }
                throw $e;
            }
            try { $this->journal->recover($id); }
            catch (\Throwable $e) { Log::warning('Committed upload publication cleanup deferred', ['error'=>$e->getMessage()]); }
            // A cleanup error cannot turn a committed share into a failure.
            return $share;
        });
    }
}
