<?php
/** Exercises real publication eligibility and locking with in-memory DB doubles. */
namespace Illuminate\Http { class JsonResponse { public function __construct(public $data, public $status, public $headers = []) {} } }
namespace Illuminate\Support { class Collection extends \ArrayObject {} }
namespace Illuminate\Support\Facades { class Log { public static function __callStatic($name,$args) {} } }
namespace App\Models {
    class Query {
        public function __construct(private string $table, private array $filters) {}
        public function where($key,$value) { $this->filters[$key]=$value; return $this; }
        public function whereNull($key) { return $this->where($key,null); }
        public function whereNotNull($key) { $this->filters[$key]='NOT_NULL'; return $this; }
        private function matches($row) { foreach ($this->filters as $k=>$v) { if ($v==='NOT_NULL' ? $row->$k===null : $row->$k!==$v) return false; } return true; }
        public function first() { foreach ($GLOBALS[$this->table] as $row) if ($this->matches($row)) return clone $row; return null; }
        public function exists() { return $this->first()!==null; }
        public function update($values) { foreach ($GLOBALS[$this->table] as $row) if ($this->matches($row)) foreach ($values as $k=>$v) $row->$k=$v; }
    }
    #[\AllowDynamicProperties] class File { public static function whereKey($id) { return new Query('files',['id'=>$id]); } }
    #[\AllowDynamicProperties] class UploadSession { public static function whereKey($id) { return new Query('sessions',['id'=>$id]); } public function getBundleFileIdsArray(){return $this->bundle_file_ids;} }
}
namespace {
    use App\Models\File; use App\Models\UploadSession; use App\Services\UploadAntivirus; use App\Services\LocalUploadLock; use Illuminate\Support\Collection; use Illuminate\Http\JsonResponse;
    function config($k,$d=null) { return $GLOBALS['settings'][$k]??$d; }
    function storage_path($p='') { return $GLOBALS['root'].'/'.$p; }
    function response() { return new class { public function json($a,$b,$c=[]) { return new JsonResponse($a,$b,$c); } }; }
    function check($condition,$name) { if (!$condition) throw new \RuntimeException('FAIL: '.$name); echo 'PASS: '.$name."\n"; $GLOBALS['count']++; }
    require __DIR__.'/../../app/Utils/PathGuard.php'; require __DIR__.'/../../app/Services/UploadAntivirus.php'; require __DIR__.'/../../app/Services/LocalUploadLock.php';
    $root=sys_get_temp_dir().'/erugo-r5-'.bin2hex(random_bytes(5)); mkdir($root.'/app/uploads',0700,true); $path=$root.'/app/uploads/finished'; file_put_contents($path,'test');
    $settings=['services.clamav.url'=>'http://scanner.test','services.clamav.max_file_size_bytes'=>100,'services.clamav.finalization_wait'=>0]; $count=0;
    $f=new File; foreach (['id'=>123,'share_id'=>null,'temp_path'=>'uploads/finished','size'=>4,'antivirus_state'=>null,'antivirus_signature'=>null,'antivirus_retry_at'=>null] as $k=>$v) $f->$k=$v;
    $s=new UploadSession; foreach (['id'=>10,'user_id'=>1,'status'=>'complete','is_bundle'=>false,'file_id'=>123] as $k=>$v) $s->$k=$v;
    $files=[$f]; $sessions=[$s]; $service=new UploadAntivirus; $loaded=clone $f; $fc=new Collection([$loaded]); $sc=new Collection([$s]);
    try {
        $f->share_id=42; $f->temp_path=null;
        check($service->rejectIfUnsafe($fc,$sc)->status===409 && $f->share_id===42 && is_file($path),'stale cleanup cannot delete finalized record');
        $f->share_id=null; $f->temp_path='uploads/finished'; $f->antivirus_state='unavailable'; $f->antivirus_signature=$service->signature($f);
        $r=$service->rejectIfUnsafe($fc,$sc); check($r->status===503 && $r->data['code']==='ANTIVIRUS_PENDING' && file_get_contents($path)==='test' && count($files)===1 && count($sessions)===1,'scanner outage retains bytes, records and retry session');
        $f->antivirus_state='invalid_response'; check($service->rejectIfUnsafe($fc,$sc)->status===503,'malformed response blocks publication without destruction');
        $f->antivirus_state='infected'; check($service->rejectIfUnsafe($fc,$sc)->status===422 && is_file($path),'malware blocked and kept private');
        $f->antivirus_state='clean'; check($service->rejectIfUnsafe($fc,$sc)===null,'verified clean upload eligible');
        $settings['services.clamav.max_file_size_bytes']=200; check($service->rejectIfUnsafe($fc,$sc)->status===503 && $f->antivirus_state===null,'policy change invalidates prior verdict');
        $f->antivirus_state='skipped'; $f->antivirus_signature=$service->signature($f); check($service->rejectIfUnsafe($fc,$sc)===null,'configured large-file bypass eligible');
        $s->is_bundle=true; $s->bundle_file_ids=[123,124]; check($service->rejectIfUnsafe($fc,$sc)->status===409,'incomplete bundle cannot publish partially');
        $s->is_bundle=false; $s->status='pending'; check($service->rejectIfUnsafe($fc,$sc)->status===409,'unfinished session cannot publish');
        $s->status='complete'; $settings['services.clamav.url']=''; $f->share_id=42; check($service->rejectIfUnsafe($fc,$sc)->status===409,'disabled scanning still checks ownership');
        $f->share_id=null; check($service->rejectIfUnsafe($fc,$sc)===null,'disabled scanning retains standard upload path');
        $lock=LocalUploadLock::acquire('upload:test'); check(is_resource($lock) && LocalUploadLock::acquire('upload:test')===null,'concurrent finalizers excluded'); LocalUploadLock::release($lock);
        $again=LocalUploadLock::acquire('upload:test'); check(is_resource($again),'lock released and reusable'); LocalUploadLock::release($again);
        echo "$count antivirus state and locking checks passed.\n";
    } finally { foreach (glob($root.'/app/private/finalization-locks/*')?:[] as $p) unlink($p); @rmdir($root.'/app/private/finalization-locks'); @rmdir($root.'/app/private'); unlink($path); rmdir($root.'/app/uploads'); rmdir($root.'/app'); rmdir($root); }
}
