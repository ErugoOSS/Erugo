<?php
namespace Tests\Feature;

use App\Models\File;
use App\Models\Share;
use App\Models\UploadSession;
use App\Models\User;
use App\Services\UploadAntivirus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File as Filesystem;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

class AntivirusRecoveryTest extends TestCase
{
    use RefreshDatabase;
    private const SCANNER = 'http://scanner.test/api/v1/scan';
    private array $paths = [];
    private User $owner;
    protected function setUp(): void {
        parent::setUp(); Cache::flush(); $this->seed(); Queue::fake();
        $this->owner=User::createAccount(['name'=>'Scanner test','email'=>'scanner-test@example.com','password'=>'password'],['active'=>true]);
        config(['services.clamav.url'=>self::SCANNER,'services.clamav.finalization_wait'=>0]);
        Http::preventStrayRequests();
    }
    protected function tearDown(): void {
        if (isset($this->owner)) foreach (Share::where('user_id',$this->owner->id)->get() as $share) Filesystem::deleteDirectory(storage_path('app/shares/'.$share->path));
        foreach ($this->paths as $p) if (is_file($p)) unlink($p);
        parent::tearDown();
    }
    private function completedUpload(): array {
        $id=bin2hex(random_bytes(16)); $temp='uploads/'.$id; $path=storage_path('app/'.$temp);
        Filesystem::ensureDirectoryExists(dirname($path)); file_put_contents($path,'test'); $this->paths[]=$path;
        $file=File::create(['name'=>'file.txt','original_name'=>'file.txt','size'=>4,'type'=>'text/plain','temp_path'=>$temp]);
        $session=UploadSession::create(['upload_id'=>$id,'user_id'=>$this->owner->id,'filename'=>'file.txt','filesize'=>4,'filetype'=>'text/plain','total_chunks'=>1,'chunks_received'=>1,'status'=>'complete','file_id'=>$file->id]);
        return [$file,$session,$path];
    }
    private function finalize(UploadSession $session, bool $native=false) {
        $this->app['auth']->forgetGuards(); $this->app['tymon.jwt']->unsetToken(); $this->app['tymon.jwt.auth']->unsetToken();
        $headers=['Authorization'=>'Bearer '.JWTAuth::fromUser($this->owner->fresh())];
        return $native ? $this->postJson('/api/app/v1/uploads/create-share',['upload_ids'=>[$session->upload_id],'name'=>'Recovered','expiry_days'=>1,'reverse_share_invite_id'=>null],$headers)
            : $this->postJson('/api/uploads/create-share-from-uploads',['upload_id'=>$session->upload_id,'uploadIds'=>[$session->upload_id],'name'=>'Recovered','expiry_date'=>now()->addDay()->toIso8601String()],$headers);
    }
    public function test_worker_outage_and_retry_preserve_completed_upload(): void {
        [$file,$session,$path]=$this->completedUpload();
        Http::fakeSequence(self::SCANNER)->push([],503)->push(['success'=>true,'data'=>['result'=>[['is_infected'=>false]]]]);
        $service=app(UploadAntivirus::class); $service->scanPending();
        $this->assertSame('unavailable',$file->fresh()->antivirus_state);
        $this->finalize($session)->assertStatus(503)->assertJsonPath('code','ANTIVIRUS_PENDING');
        $this->assertSame('test',file_get_contents($path)); $this->assertNotNull($session->fresh()); $this->assertSame(0,Share::count());
        $file->antivirus_retry_at=now()->subSecond(); $file->save(); $service->scanPending();
        $this->assertSame('clean',$file->fresh()->antivirus_state);
        $this->finalize($session)->assertOk(); $this->assertSame(1,Share::count()); $this->assertNotNull($file->fresh()->share_id); $this->assertNull($session->fresh());
        // A stale request carrying the pre-publication models cannot remove a committed record.
        $this->assertSame(409,$service->rejectIfUnsafe(collect([$file]),collect([$session]))->getStatusCode()); $this->assertNotNull($file->fresh()->share_id);
    }
    public function test_infected_upload_cannot_be_published_through_native_api(): void {
        [$file,$session,$path]=$this->completedUpload();
        Http::fake([self::SCANNER=>Http::response(['success'=>true,'data'=>['result'=>[['is_infected'=>true]]]])]);
        app(UploadAntivirus::class)->scanPending();
        $this->finalize($session,true)->assertStatus(422)->assertJsonPath('code','ANTIVIRUS_REJECTED');
        $this->assertSame(0,Share::count()); $this->assertNull($file->fresh()->share_id); $this->assertSame('test',file_get_contents($path));
    }
}
