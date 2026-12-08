<?php
/** Real filesystem, actual journal service, in-memory DB doubles. Exercises
 * crash windows without Laravel dependencies. Real DB integration is in the
 * separate PHPUnit feature suite. */
namespace Illuminate\Support\Facades {
    class Log { public static function __callStatic($name,$args) {} }
    class DB {
        public static array $tables = [];
        public static function table($name) { return new \FakeQuery($name); }
        public static function transaction($action) { $before=self::$tables; try {return $action();} catch (\Throwable $e) {self::$tables=$before; throw $e;} }
        public static function connection() { return new class { public function getDriverName(){return 'fake';} }; }
    }
}
namespace App\Models {
    class File { public static function whereKey($id) {return \Illuminate\Support\Facades\DB::table('files')->where('id',$id);} }
    class Share { public static function where($key,$value) {return \Illuminate\Support\Facades\DB::table('shares')->where($key,$value);} }
    class UploadSession {
        public static function whereKey($id) {return \Illuminate\Support\Facades\DB::table('sessions')->where('id',$id);}
        public static function where($key,$value) {return \Illuminate\Support\Facades\DB::table('sessions')->where($key,$value);}
    }
}
namespace {
    use Illuminate\Support\Facades\DB;
    use App\Services\PublicationFilesystem;
    use App\Services\PublicationJournal;
    use App\Services\LocalUploadLock;
    use App\Services\DiagnosticsRedactor;
    class FakeQuery {
        private array $filters=[];
        public function __construct(private string $table) {}
        public function where($k,$v) { $this->filters[$k]=$v;return $this; }
        public function whereNull($k){return $this->where($k,null);}
        private function matches($row){foreach($this->filters as $k=>$v) if(($row[$k]??null)!==$v)return false;return true;}
        public function first(){foreach(DB::$tables[$this->table]??[] as $r)if($this->matches($r))return (object)$r;return null;}
        public function exists(){return $this->first()!==null;}
        public function insert($row){DB::$tables[$this->table][]=$row;}
        public function update($data){$n=0;foreach(DB::$tables[$this->table] as &$r)if($this->matches($r)){$r=array_replace($r,$data);$n++;}return $n;}
        public function delete(){$n=0;foreach(DB::$tables[$this->table]??[] as $i=>$r)if($this->matches($r)){unset(DB::$tables[$this->table][$i]);$n++;}return $n;}
    }
    function config($k,$d=null){return $GLOBALS['settings'][$k]??$d;}
    function now(){return date('c');}
    function storage_path($p=''){return $GLOBALS['root'].'/'.$p;}
    function check($condition,$name){if(!$condition)throw new \RuntimeException('FAIL: '.$name);echo 'PASS: '.$name."\n";$GLOBALS['count']++;}
    function rejects(callable $fn):bool{try{$fn();return false;}catch(\RuntimeException){return true;}}
    function rmTree($dir){if(!is_dir($dir))return;foreach(new \FilesystemIterator($dir,\FilesystemIterator::SKIP_DOTS) as $e){if($e->isDir()&&!$e->isLink())rmTree($e->getPathname());else unlink($e->getPathname());}rmdir($dir);}
    require __DIR__.'/../../app/Services/PublicationFilesystem.php';
    require __DIR__.'/../../app/Services/PublicationJournal.php';
    require __DIR__.'/../../app/Services/LocalUploadLock.php';
    require __DIR__.'/../../app/Services/DiagnosticsRedactor.php';
    $root=sys_get_temp_dir().'/erugo-r6-'.bin2hex(random_bytes(6));
    mkdir($root.'/app/uploads',0700,true);mkdir($root.'/app/shares',0700,true);
    $fs=new PublicationFilesystem($root.'/app');$journal=new PublicationJournal($fs);$count=0;
    $settings=['services.convertx.token'=>'long-secret-test-token'];
    function fixture(string $name,bool $bundle=false):array {
        global $root,$fs,$journal;
        DB::$tables=['upload_publications'=>[],'upload_publication_uploads'=>[],'files'=>[],'sessions'=>[],'shares'=>[]];
        $directory='shares/1/'.$name;
        $id=substr(hash('sha256',$name),0,32);
        $source='uploads/'.$id.($bundle?'_extracted/nested/a.txt':'');
        $path=$fs->path($source);if(!is_dir(dirname($path)))mkdir(dirname($path),0700,true);
        file_put_contents($path,'bytes-'.$name);
        if(!$bundle)file_put_contents($fs->path('uploads/'.$id.'.info'),'metadata');
        DB::$tables['files'][]=['id'=>1,'share_id'=>null,'temp_path'=>$source];
        DB::$tables['sessions'][]=['id'=>1,'user_id'=>1,'upload_id'=>$id,'status'=>'complete'];
        $entry=['file_id'=>1,'source'=>$source,'target'=>$directory.'/nested/a.txt','identity'=>$fs->identity($source)];
        $plan=['directory'=>$directory,'entries'=>[$entry],'sessions'=>[['id'=>1,'upload_id'=>$id,'is_bundle'=>$bundle]]];
        $key=$journal->prepare(1,$plan);
        return [$key,$entry,$plan,$id];
    }
    try {
        [$key,$entry,$plan,$id]=fixture('no-move');
        check($journal->protectsUpload($id)&&$journal->protectsUser(1),'durable journal guards upload and user');
        check($journal->recover($key)==='restored'&&$fs->exists($entry['source'])&&!$journal->protectsUpload($id),'crash before directory creation retains source and clears journal');
        [$key,$entry,$plan,$id]=fixture('foreign-dir');
        $fs->prepareDirectory($plan['directory']);file_put_contents($fs->path($plan['directory'].'/unrelated'),'other');
        check($journal->recover($key)==='restored'&&file_get_contents($fs->path($plan['directory'].'/unrelated'))==='other','unowned directory is never removed');
        [$key,$entry,$plan,$id]=fixture('mid-move',true);
        $fs->prepareDirectory($plan['directory']);$journal->markDirectoryOwned($key);
        $pid=pcntl_fork();if($pid<0)throw new \RuntimeException('fork failed');
        if($pid===0){$fs->move($entry['source'],$entry['target'],$entry['identity']);posix_kill(getmypid(),SIGKILL);exit(99);}
        pcntl_waitpid($pid,$status);
        check(pcntl_wifsignaled($status)&&$fs->exists($entry['target'])&&!$fs->exists($entry['source']),'real process killed after atomic file move');
        check($fs->identity($entry['target'])===$entry['identity'],'atomic move preserves inode and size without copy');
        check($journal->recover($key)==='restored'&&file_get_contents($fs->path($entry['source']))==='bytes-mid-move'&&!$fs->exists($plan['directory']),'prepared crash rolls back bytes and removes empty directories');
        check($journal->recover($key)==='absent','recovery is idempotent');
        [$key,$entry,$plan,$id]=fixture('committed');
        $fs->prepareDirectory($plan['directory']);$journal->markDirectoryOwned($key);$fs->move($entry['source'],$entry['target'],$entry['identity']);
        DB::$tables['sessions']=[];DB::$tables['files'][0]['share_id']=42;DB::$tables['files'][0]['temp_path']=null;
        $journal->markCommitted($key,42);
        check($journal->recover($key)==='committed'&&file_get_contents($fs->path($entry['target']))==='bytes-committed'&&!$fs->exists('uploads/'.$id.'.info'),'committed crash cleans metadata only, never moves destination back');
        [$key,$entry,$plan,$id]=fixture('ambiguous');$fs->prepareDirectory($plan['directory']);$journal->markDirectoryOwned($key);mkdir(dirname($fs->path($entry['target'])),0700,true);file_put_contents($fs->path($entry['target']),'different');
        check(rejects(fn()=>$journal->recover($key))&&$fs->exists($entry['source'])&&$fs->exists($entry['target'])&&$journal->protectsUpload($id),'both paths existing requires manual recovery and preserves bytes');
        [$key,$entry,$plan,$id]=fixture('owner-change');$fs->prepareDirectory($plan['directory']);$journal->markDirectoryOwned($key);$fs->move($entry['source'],$entry['target'],$entry['identity']);DB::$tables['files'][0]['share_id']=42;
        check(rejects(fn()=>$journal->recover($key))&&$fs->exists($entry['target']),'changed ownership refuses rollback');
        [$key,$entry,$plan,$id]=fixture('rollback-conflict');$fs->prepareDirectory($plan['directory']);$journal->markDirectoryOwned($key);$fs->move($entry['source'],$entry['target'],$entry['identity']);DB::$tables['shares'][]=['path'=>substr($plan['directory'],7)];
        check(rejects(fn()=>$journal->recover($key))&&$fs->exists($entry['target']),'share path conflict refuses rollback');
        check(rejects(fn()=>$fs->path('uploads/../shares/bad')),'path traversal rejected');
        symlink($root.'/app/shares',$root.'/app/uploads/symlink');
        check(rejects(fn()=>$fs->path('uploads/symlink/file')),'symlink path rejected');
        $lock=LocalUploadLock::acquire('upload:test');check(is_resource($lock)&&LocalUploadLock::acquire('upload:test')===null,'same OS lock excludes concurrent work');LocalUploadLock::release($lock);
        $redacted=DiagnosticsRedactor::scrub("Authorization: Bearer abc123secret\nCookie: some-cookie\nMail to carol@example.com failed\nlong-secret-test-token\n{\"filename\":\"private.pdf\",\"upload_id\":\"abc123\",\"url\":\"http://192.168.1.1:3000/api/v1/scan\"}");
        check(str_contains($redacted,'Bearer [token]')&&str_contains($redacted,'Mail to [email] failed')&&!str_contains($redacted,'some-cookie')&&!str_contains($redacted,'private.pdf')&&!str_contains($redacted,'long-secret-test-token')&&!str_contains($redacted,'192.168.1.1'),'diagnostics redacts secrets and structured private fields');
        echo "$count r6 filesystem/journal/diagnostic checks passed.\n";
    }finally{rmTree($root);}
}
