<?php

namespace Tests\Feature;

use App\Models\File;
use App\Models\Share;
use App\Models\UploadSession;
use App\Models\User;
use App\Services\LocalUploadLock;
use App\Services\NewSharePublication;
use App\Services\PublicationFilesystem;
use App\Services\PublicationJournal;
use App\Services\TemporaryUploadCleanup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File as Fs;
use Tests\TestCase;

class JournaledPublicationTest extends TestCase
{
    use RefreshDatabase;
    private string $storage;
    private User $owner;
    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir().'/erugo-r6-feature-'.bin2hex(random_bytes(6));
        Fs::makeDirectory($this->storage.'/app/uploads',0750,true);
        Fs::makeDirectory($this->storage.'/app/shares',0750,true);
        $this->app->useStoragePath($this->storage);
        $this->owner=User::factory()->create(['active'=>true,'is_guest'=>false]);
    }
    protected function tearDown(): void
    {
        if (isset($this->storage)) Fs::deleteDirectory($this->storage);
        parent::tearDown();
    }
    private function fixture(): array
    {
        $id=bin2hex(random_bytes(16));$path='uploads/'.$id;
        file_put_contents(storage_path('app/'.$path),'test data');
        file_put_contents(storage_path('app/'.$path.'.info'),'{}');
        $file=File::create(['name'=>'test.txt','original_name'=>'test.txt','type'=>'text/plain','size'=>9,'temp_path'=>$path]);
        $session=UploadSession::create(['upload_id'=>$id,'user_id'=>$this->owner->id,'filename'=>'test.txt','filesize'=>9,'filetype'=>'text/plain','total_chunks'=>1,'chunks_received'=>1,'status'=>'complete','file_id'=>$file->id]);
        $fs=app(PublicationFilesystem::class);
        $directory='shares/'.$this->owner->id.'/r6-test-'.$id;
        $entry=['file_id'=>$file->id,'source'=>$path,'target'=>$directory.'/test.txt','identity'=>$fs->identity($path)];
        $plan=['directory'=>$directory,'entries'=>[$entry],'sessions'=>[['id'=>$session->id,'upload_id'=>$id,'is_bundle'=>false]]];
        return [$file,$session,$entry,$plan];
    }
    public function test_new_share_publication_preserves_inode_and_consumes_session(): void
    {
        [$file,$session,$entry,$plan]=$this->fixture();
        $share=app(NewSharePublication::class)->publish(['name'=>'r6 test','description'=>'','long_id'=>basename($plan['directory']),'path'=>substr($plan['directory'],7),'user_id'=>$this->owner->id,'expires_at'=>now()->addDay(),'size'=>9,'file_count'=>1,'status'=>'ready'],$this->owner,null,collect([$file]),collect([$session]),fn()=> '');
        $this->assertSame($share->id,$file->fresh()->share_id);
        $this->assertNull($session->fresh());
        $this->assertSame($entry['identity'],app(PublicationFilesystem::class)->identity($entry['target']));
        $this->assertFileDoesNotExist(storage_path('app/'.$entry['source']));
        $this->assertSame(0,DB::table('upload_publications')->count());
    }
    public function test_precommit_recovery_restores_files_and_preserves_sessions(): void
    {
        [$file,$session,$entry,$plan]=$this->fixture();
        $journal=app(PublicationJournal::class);$fs=app(PublicationFilesystem::class);
        $id=$journal->prepare($this->owner->id,$plan);$fs->prepareDirectory($plan['directory']);$journal->markDirectoryOwned($id);$fs->move($entry['source'],$entry['target'],$entry['identity']);
        $this->assertTrue(PublicationJournal::protectsUpload($session->upload_id));
        config(['services.tusd.hook_secret'=>'r6-hook-secret']);
        $this->postJson('/api/tusd-hooks/rate',['upload_id'=>$session->upload_id,'guard_only'=>true],['Hook-Secret'=>'r6-hook-secret'])->assertStatus(409);
        $this->assertSame(1,$journal->recoverAll()['restored']);
        $this->assertSame('test data',file_get_contents(storage_path('app/'.$entry['source'])));
        $this->assertNotNull($session->fresh());$this->assertNull($file->fresh()->share_id);
        $this->assertSame(0,Share::count());$this->assertFalse(PublicationJournal::protectsUpload($session->upload_id));
    }
    public function test_retention_defers_active_upload_then_removes_only_stale_temporary_records(): void
    {
        [$file,$session,$entry,$plan]=$this->fixture();
        $old=now()->subDays(8);
        DB::table('upload_sessions')->where('id',$session->id)->update(['created_at'=>$old,'updated_at'=>$old]);
        DB::table('files')->where('id',$file->id)->update(['created_at'=>$old,'updated_at'=>$old,'antivirus_state'=>'infected']);
        touch(storage_path('app/'.$entry['source']),$old->timestamp);touch(storage_path('app/'.$entry['source'].'.info'),$old->timestamp);
        $lock=LocalUploadLock::acquire('upload:'.$session->upload_id);
        try { app(TemporaryUploadCleanup::class)->prune();$this->assertFileExists(storage_path('app/'.$entry['source']));$this->assertNotNull($session->fresh()); }
        finally { LocalUploadLock::release($lock); }
        app(TemporaryUploadCleanup::class)->prune();
        $this->assertFileDoesNotExist(storage_path('app/'.$entry['source']));$this->assertNull($file->fresh());$this->assertNull($session->fresh());
    }
}
