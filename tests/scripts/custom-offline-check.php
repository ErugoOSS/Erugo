<?php
/** Isolated scanner/range smoke tests. No framework dependencies or live data. */
namespace Illuminate\Support\Facades {
    class Log { public static function __callStatic($name, $args) {} }
    class Http {
        public static array $calls = [];
        public static mixed $result;
        public static int $status = 200;
        public static bool $fail = false;
        public static function timeout($seconds) { return new self; }
        public function connectTimeout($seconds) { return $this; }
        public function attach($field, $handle, $filename) { self::$calls[] = [$field, stream_get_contents($handle), $filename]; return $this; }
        public function post($url) { if (self::$fail) throw new \RuntimeException('unreachable'); return $this; }
        public function successful() { return self::$status >= 200 && self::$status < 300; }
        public function json() { return self::$result; }
        public function status() { return self::$status; }
        public function body() { return json_encode(self::$result); }
    }
}
namespace Symfony\Component\HttpFoundation {
    class HeaderUtils { const DISPOSITION_ATTACHMENT = 'attachment'; public static function makeDisposition($type, $name, $fallback) { return "$type; filename=$fallback"; } }
    class Response { public function __construct(public $content='',public $status=200,public $headers=[]) {} }
}
namespace {
    use Illuminate\Support\Facades\Http;
    use Symfony\Component\HttpFoundation\Response;
    $root = sys_get_temp_dir() . '/erugo-test-' . bin2hex(random_bytes(6));
    mkdir($root . '/app', 0700, true);
    $settings = ['services.clamav.url'=>'http://mock-scanner/api/v1/scan','services.clamav.max_file_size_bytes'=>100];
    function config($key,$default=null) { global $settings; return $settings[$key] ?? $default; }
    function env($key,$default=null) { return $default; }
    function storage_path($path='') { global $root; return "$root/$path"; }
    function request() { global $req; return $req; }
    function response() { return new class { public function stream($cb,$status,$headers) { return new Response($cb,$status,$headers); } }; }
    class MockRequest {
        public function __construct(public array $headers=[],public string $method='GET') {}
        public function header($name) { return $this->headers[$name] ?? null; }
        public function hasHeader($name) { return array_key_exists($name,$this->headers); }
        public function isMethod($method) { return $this->method === $method; }
    }
    $count=0;
    function check($condition,$name) { global $count; if (!$condition) throw new \RuntimeException("FAIL: $name"); echo "PASS: $name\n"; $count++; }
    require __DIR__.'/../../app/Services/ClamavScanner.php';
    require __DIR__.'/../../app/Services/BandwidthLimiter.php';
    try {
        $path = storage_path('app/test.txt'); file_put_contents($path,'0123456789');
        $scanner = new \App\Services\ClamavScanner;
        Http::$result=['success'=>true,'data'=>['result'=>[['is_infected'=>false]]]];
        check($scanner->scanPath('test.txt'), 'clean scanner response');
        check(Http::$calls[0] === ['FILES','0123456789','test.txt'], 'multipart field and bytes unchanged');
        Http::$result=['data'=>['result'=>[['is_infected'=>0]]]];
        check($scanner->scanPath('test.txt'), 'legacy numeric response without success field');
        Http::$result=['success'=>true,'data'=>['result'=>[['is_infected'=>true]]]];
        check(!$scanner->scanPath('test.txt'), 'infected file rejected');
        Http::$result=['success'=>true,'data'=>['result'=>[]]];
        check(!$scanner->scanPath('test.txt'), 'empty result rejected');
        Http::$result=['success'=>true,'data'=>['result'=>[['is_infected'=>null]]]];
        check(!$scanner->scanPath('test.txt'), 'unknown status rejected');
        Http::$result=['success'=>false,'data'=>['result'=>[['is_infected'=>false]]]];
        check(!$scanner->scanPath('test.txt'), 'explicit scanner failure rejected');
        Http::$status=503; check(!$scanner->scanPath('test.txt'),'HTTP error rejected'); Http::$status=200;
        Http::$fail=true; check(!$scanner->scanPath('test.txt'),'scanner exception rejected'); Http::$fail=false;
        check(!$scanner->scanPath('missing.txt'),'missing file rejected');
        $settings['services.clamav.max_file_size_bytes']=9;
        $before=count(Http::$calls); check($scanner->scanPath('test.txt') && $before===count(Http::$calls),'configured oversize bypass');
        $settings['services.clamav.url']=''; check($scanner->scanPath('test.txt'),'scanner-disabled mode');
        $limiter = new \App\Services\BandwidthLimiter;
        $req=new MockRequest(['Range'=>'bytes=2-5']);
        $res=$limiter->fileResponse($path,'test.txt',1000000,'test',null,'"tag"');
        check($res->status===206 && $res->headers['Content-Range']==='bytes 2-5/10' && $res->headers['Content-Length']==='4','partial range headers');
        ob_start(); ($res->content)(); $body=ob_get_clean(); check($body==='2345','exact range bytes');
        $req=new MockRequest(['Range'=>'bytes=-3']); $res=$limiter->fileResponse($path,'test.txt',1000000,'test');
        check($res->headers['Content-Range']==='bytes 7-9/10','suffix range');
        $req=new MockRequest(['Range'=>'bytes=10-']); check($limiter->fileResponse($path,'test.txt',1000000,'test')->status===416,'invalid range rejected');
        $req=new MockRequest(['Range'=>'bytes=2-5','If-Range'=>'"old"']); check($limiter->fileResponse($path,'test.txt',1000000,'test',null,'"tag"')->status===200,'stale If-Range restarts download');
        $req=new MockRequest([],'HEAD'); $res=$limiter->fileResponse($path,'test.txt',1000000,'test'); check($res->content==='' && $res->headers['Content-Length']==='10','HEAD response');
        $limiter->waitForSlot('aggregate',10000,100000); $start=microtime(true); $limiter->waitForSlot('aggregate',10000,100000);
        check(microtime(true)-$start >= 0.075,'shared bandwidth scheduling');
        echo "$count offline checks passed.\n";
    } finally {
        foreach (glob(storage_path('app/rate-limits/*')) ?: [] as $f) unlink($f);
        if (is_dir(storage_path('app/rate-limits'))) rmdir(storage_path('app/rate-limits'));
        unlink(storage_path('app/test.txt')); rmdir(storage_path('app')); rmdir($root);
    }
}
