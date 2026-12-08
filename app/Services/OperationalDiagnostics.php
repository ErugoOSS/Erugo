<?php

namespace App\Services;

use App\Models\File;
use App\Models\UploadSession;
use App\Utils\PathGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Read-only aggregate support data; never export a journal plan, token,
 * scanner address, filename, share ID or user ID. */
final class OperationalDiagnostics
{
    public static function heartbeat(string $phase, bool $force = false): void
    {
        $dir = storage_path('app/private/operations');
        $path = $dir . '/antivirus.json';
        try {
            if (!is_dir($dir) && !@mkdir($dir,0700,true) && !is_dir($dir)) return;
            clearstatcache(true,$path);
            if (!$force && is_file($path) && time() - filemtime($path) < 30) return;
            $tmp = tempnam($dir,'.heartbeat-');
            if ($tmp === false) return;
            try {
                if (file_put_contents($tmp,json_encode(['timestamp'=>time(),'phase'=>$phase],JSON_THROW_ON_ERROR)) === false || !@rename($tmp,$path)) throw new \RuntimeException('Cannot write antivirus heartbeat');
            } finally { if (is_file($tmp)) @unlink($tmp); }
        } catch (\Throwable $e) {
            // Monitoring failure must never change an antivirus verdict.
            Log::warning('Antivirus heartbeat unavailable');
        }
    }

    private function readMetrics(string $name, array $allowed): ?array
    {
        $path = storage_path('app/private/operations/' . $name . '.json');
        if (!is_file($path) || is_link($path)) return null;
        $value = json_decode((string)@file_get_contents($path,false,null,0,8192),true);
        if (!is_array($value) || !isset($value['timestamp']) || !is_numeric($value['timestamp'])) return null;
        $safe = array_intersect_key($value,array_flip($allowed));
        $safe['age_seconds'] = max(0,time()-(int)$value['timestamp']);
        return $safe;
    }

    public function snapshot(): array
    {
        $states = File::whereNull('share_id')->whereNotNull('temp_path')->select('antivirus_state',DB::raw('count(*) as total'))->groupBy('antivirus_state')->get();
        $verdicts = array_fill_keys(['pending','clean','infected','skipped','unavailable','invalid_response','other'],0);
        foreach ($states as $state) {
            $key = $state->antivirus_state ?? 'pending';
            $verdicts[array_key_exists($key,$verdicts) ? $key : 'other'] += (int)$state->total;
        }
        $antivirus = $this->readMetrics('antivirus',['timestamp','phase']);
        $proxy = $this->readMetrics('tus-proxy',['timestamp','requests','active_requests','body_bytes_read','limited_requests','lock_rejections','guard_failures','policy_failures']);
        return [
            'integrations'=>['clamav_configured'=>(bool)config('services.clamav.url'),'legacy_token_configured'=>(bool)config('services.convertx.token'),'legacy_owner_configured'=>(bool)config('services.convertx.user_id')],
            'antivirus'=>['temporary_file_verdicts'=>$verdicts,'worker_heartbeat'=>$antivirus,'timeout_seconds'=>max(5,min(600,(int)config('services.clamav.timeout',120)))],
            'tus_proxy'=>$proxy,
            'publication_journal'=>[
                'prepared'=>DB::table('upload_publications')->where('state','prepared')->count(),
                'committed_cleanup_pending'=>DB::table('upload_publications')->where('state','committed')->count(),
                'protected_uploads'=>DB::table('upload_publication_uploads')->count(),
                'oldest_pending_at'=>DB::table('upload_publications')->min('created_at'),
            ],
            'temporary_uploads'=>['retention_days'=>7,'sessions_by_status'=>UploadSession::select('status',DB::raw('count(*) as total'))->groupBy('status')->pluck('total','status')->all()],
        ];
    }

    /** Sample metadata and stat files, never read file contents or mutate them.
     * Legacy ZIP-backed files are reported separately, not called missing. */
    public function integrity(int $limit = 1000): array
    {
        $limit = max(1,min(100000,$limit));
        $result = ['ready_files_checked'=>0,'ready_files_missing'=>0,'ready_files_size_mismatch'=>0,'legacy_zip_backed'=>0,'ready_sample_truncated'=>false,'temporary_files_checked'=>0,'temporary_files_missing'=>0,'temporary_sample_truncated'=>false,'journal_protected_skipped'=>0];
        $files = File::whereHas('share',fn ($q)=>$q->where('status','ready'))->with('share')->orderBy('id')->limit($limit+1)->get();
        $result['ready_sample_truncated'] = $files->count() > $limit;
        $sharesRoot = storage_path('app/shares');
        foreach ($files->take($limit) as $file) {
            $result['ready_files_checked']++;
            $folder = $file->share->folderPath();
            $path = PathGuard::isWithin($folder,$sharesRoot) ? PathGuard::singleShareFile($folder,$file->full_path,$file->name) : null;
            if ($path) {
                $size = @filesize($path);
                if ($size === false) $result['ready_files_missing']++;
                elseif ($size !== (int)$file->size) $result['ready_files_size_mismatch']++;
            } elseif (($zip = $file->share->zipPath()) && PathGuard::isWithin($zip,$sharesRoot)) $result['legacy_zip_backed']++;
            else $result['ready_files_missing']++;
        }
        $temps = File::whereNull('share_id')->whereNotNull('temp_path')->orderBy('id')->limit($limit+1)->get();
        $result['temporary_sample_truncated'] = $temps->count() > $limit;
        foreach ($temps->take($limit) as $file) {
            if (preg_match('/^uploads\/([a-f0-9]{1,128})(?:_extracted\/|$)/iD',$file->temp_path,$matches) && PublicationJournal::protectsUpload($matches[1])) { $result['journal_protected_skipped']++; continue; }
            $result['temporary_files_checked']++;
            $path = storage_path('app/'.$file->temp_path);
            if (!is_file($path) || !PathGuard::isWithin($path,storage_path('app/uploads'))) $result['temporary_files_missing']++;
        }
        return $result;
    }
}
