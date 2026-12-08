<?php
namespace App\Services;

use App\Models\File;
use App\Models\UploadSession;
use App\Utils\PathGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class UploadAntivirus
{
    /** Bind the result to the completed temporary file and current policy. */
    public function signature(File $file): ?string
    {
        if ($file->share_id !== null || !$file->temp_path) return null;
        $path = storage_path('app/' . $file->temp_path);
        clearstatcache(true, $path);
        if (!PathGuard::isWithin($path, storage_path('app/uploads')) || !is_file($path) || is_link($path)) return null;
        $stat = @stat($path);
        if (!$stat || (int) $stat['size'] !== (int) $file->size) return null;
        return hash('sha256', json_encode([$file->temp_path, $stat['dev'], $stat['ino'], $stat['size'], $stat['mtime'], $stat['ctime'], config('services.clamav.url'), config('services.clamav.max_file_size_bytes')]));
    }

    private function temporary(int $id)
    {
        return File::whereKey($id)->whereNull('share_id')->whereNotNull('temp_path');
    }

    /** Dedicated CLI worker: only completed temporary records, no HTTP workers.
     * Never delete any records or bytes based on a scanner response. An infected
     * file remains inaccessible in private temporary storage until normal cleanup. */
    public function scanPending(): void
    {
        OperationalDiagnostics::heartbeat('idle');
        if (!config('services.clamav.url')) return;
        $files = File::whereNull('share_id')->whereNotNull('temp_path')->where('created_at', '>=', now()->subDays(7))
            ->where(function ($q) {
                $q->whereNull('antivirus_state')->orWhere(function ($q) {
                    $q->whereIn('antivirus_state', ['unavailable', 'invalid_response'])->where('antivirus_retry_at', '<=', now());
                });
            })->orderByRaw('CASE WHEN antivirus_state IS NULL THEN 0 ELSE 1 END')->orderBy('id')->limit(20)->get();
        foreach ($files as $candidate) {
            $lock = LocalUploadLock::acquire('scan:' . $candidate->id);
            if (!$lock) continue;
            try {
                $file = $this->temporary($candidate->id)->first();
                if (!$file || in_array($file->antivirus_state, ['clean','skipped','infected'], true)) continue;
                OperationalDiagnostics::heartbeat('scanning', true);
                $signature = $this->signature($file);
                $result = $signature ? app(ClamavScanner::class)->scanResult($file->temp_path) : 'unavailable';
                $fresh = $this->temporary($file->id)->first();
                if (!$fresh || $fresh->temp_path !== $file->temp_path) continue;
                if ($signature !== $this->signature($fresh)) { $result = 'unavailable'; $signature = null; }
                $this->temporary($file->id)->where('temp_path', $file->temp_path)->update([
                    'antivirus_state' => $result, 'antivirus_signature' => $signature,
                    'antivirus_retry_at' => in_array($result, ['unavailable','invalid_response'], true) ? now()->addSeconds(30) : null,
                ]);
            } catch (\Throwable $e) {
                Log::error('Background antivirus scan failed', ['file_id'=>$candidate->id, 'error'=>$e->getMessage()]);
                $this->temporary($candidate->id)->update(['antivirus_state'=>'unavailable','antivirus_retry_at'=>now()->addSeconds(30)]);
            } finally { LocalUploadLock::release($lock); OperationalDiagnostics::heartbeat('idle', true); }
        }
    }

    /** Finalization runs under the user's OS lock. Read ownership again, even
     * with scanning disabled; the scanner cannot delete a committed file. */
    public function rejectIfUnsafe(Collection $files, Collection $sessions): ?JsonResponse
    {
        $expected = [];
        foreach ($sessions as $session) {
            $ids = $session->is_bundle ? $session->getBundleFileIdsArray() : [$session->file_id];
            if (!$ids || in_array(null, $ids, true)) return $this->conflict();
            foreach ($ids as $id) $expected[] = (int) $id;
        }
        $actual = [];
        foreach ($files as $file) $actual[] = (int) $file->id;
        sort($expected); sort($actual);
        if (!$expected || $actual !== $expected || count(array_unique($expected)) !== count($expected)) return $this->conflict();
        $enabled = (bool) config('services.clamav.url');
        $deadline = microtime(true) + ($enabled ? max(0, min(90, (int) config('services.clamav.finalization_wait', 25))) : 0);
        do {
            $pending = false;
            foreach ($sessions as $session) {
                if (!UploadSession::whereKey($session->id)->where('user_id', $session->user_id)->where('status','complete')->exists()) return $this->conflict();
            }
            foreach ($files as $file) {
                $fresh = $this->temporary($file->id)->first();
                if (!$fresh || $fresh->temp_path !== $file->temp_path || !($signature = $this->signature($fresh))) return $this->conflict();
                if (!$enabled) continue;
                if ($fresh->antivirus_signature !== $signature && $fresh->antivirus_state !== null) {
                    $this->temporary($fresh->id)->where('antivirus_state', $fresh->antivirus_state)->where('antivirus_signature', $fresh->antivirus_signature)->update(['antivirus_state'=>null,'antivirus_signature'=>null,'antivirus_retry_at'=>null]);
                    $pending = true; continue;
                }
                if ($fresh->antivirus_state === 'infected') return response()->json(['status'=>'error','code'=>'ANTIVIRUS_REJECTED','message'=>'Uploaded file failed antivirus scan and was rejected.'],422);
                if (!in_array($fresh->antivirus_state, ['clean','skipped'], true)) $pending = true;
            }
            if (!$pending) return null;
            if (microtime(true) >= $deadline) break;
            usleep(250000);
        } while (true);
        return response()->json(['status'=>'error','code'=>'ANTIVIRUS_PENDING','message'=>'Antivirus scan pending or temporarily unavailable. Uploaded files are retained; retry finalization.'],503,['Retry-After'=>'3']);
    }

    private function conflict(): JsonResponse
    {
        return response()->json(['status'=>'error','code'=>'UPLOAD_ALREADY_FINALIZED','message'=>'An upload is missing or has already been finalized.'],409);
    }
}
