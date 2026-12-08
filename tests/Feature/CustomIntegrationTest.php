<?php

namespace Tests\Feature;

use App\Models\File;
use App\Models\ReverseShareInvite;
use App\Models\Setting;
use App\Models\Share;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File as Filesystem;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Cache;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/** Run against a disposable test database AND storage volume, never production. */
class CustomIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private const TOKEN = 'integration-regression-test-only';
    private const SCANNER = 'http://scanner.test/api/v1/scan';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
        Queue::fake();
        $this->owner = User::createAccount([
            'name' => 'Integration Owner', 'email' => 'integration@example.com', 'password' => 'password',
        ], ['active' => true]);
        config(['services.convertx.token' => self::TOKEN, 'services.convertx.user_id' => $this->owner->id,
            'services.clamav.url' => self::SCANNER, 'services.clamav.max_file_size_bytes' => 1900000000]);
        Setting::where('key', 'allow_reverse_shares')->update(['value' => 'true']);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        if (isset($this->owner)) {
            foreach (Share::where('user_id', $this->owner->id)->get() as $share) {
                Filesystem::deleteDirectory(storage_path('app/shares/' . $share->path));
                $state = storage_path('app/rate-limits/' . hash('sha256', 'share:' . $share->id) . '.json');
                if (is_file($state)) unlink($state);
            }
        }
        parent::tearDown();
    }

    private function convert(array $data = [], array $headers = [])
    {
        return $this->post('/api/integrations/convertx/share', array_merge([
            'file' => UploadedFile::fake()->createWithContent('converted.txt', 'test conversion'),
            'name' => 'Conversion', 'download_speed_limit_kbps' => 5000,
        ], $data), array_merge(['Accept' => 'application/json', 'X-Erugo-Api-Token' => self::TOKEN], $headers));
    }

    public function test_convertx_accepts_both_token_forms_and_returns_old_contract_with_ready_files(): void
    {
        Http::fake([self::SCANNER => Http::response(['success' => true, 'data' => ['result' => [['is_infected' => false]]]])]);
        $this->convert([], ['X-Erugo-Api-Token' => 'wrong'])->assertStatus(401);
        $response = $this->convert(['recipientEmail' => 'recipient@example.com', 'recipientName' => 'Recipient'],
            ['X-Erugo-Api-Token' => '', 'Authorization' => 'Bearer ' . self::TOKEN]);
        $response->assertOk()->assertJsonPath('status', 'success')->assertJsonPath('email_sent', true)
            ->assertJsonPath('data.share.download_speed_limit_kbps', 5000);
        $share = Share::findOrFail($response->json('data.share.id'));
        $this->assertSame('ready', $share->status);
        $this->assertSame($response->json('share_url'), $response->json('data.share.url'));
        $file = File::where('share_id', $share->id)->sole();
        $this->assertSame('converted.txt', $file->original_name);
        $this->assertNotNull($file->storage_id);
        $this->assertSame('test conversion', file_get_contents(storage_path('app/shares/' . $share->path . '/' . $file->name)));
        Http::assertSentCount(1);
    }

    public function test_convertx_rejects_malware_and_invalid_scanner_results(): void
    {
        Http::fakeSequence(self::SCANNER)->push(['success' => true, 'data' => ['result' => [['is_infected' => true]]]])
            ->push(['success' => true, 'data' => ['result' => []]])->push([], 503);
        $this->convert()->assertStatus(422);
        $this->convert()->assertStatus(503)->assertJsonPath('code', 'ANTIVIRUS_PENDING');
        $this->convert()->assertStatus(503)->assertJsonPath('code', 'ANTIVIRUS_PENDING');
        $this->assertDatabaseMissing('shares', ['user_id' => $this->owner->id]);
    }

    public function test_oversized_file_retains_configured_scan_bypass(): void
    {
        config(['services.clamav.max_file_size_bytes' => 1]);
        Http::fake();
        $this->convert()->assertOk();
        Http::assertNothingSent();
    }

    public function test_filebrowser_token_invites_existing_user_and_guest_without_a_login_session(): void
    {
        $recipient = User::createAccount(['name' => 'Recipient', 'email' => 'recipient@example.com', 'password' => 'password'], ['active' => true]);
        $data = ['recipient_name' => 'Recipient', 'recipient_email' => 'RECIPIENT@example.com', 'upload_speed_limit_kbps' => 10000];
        $url = '/api/integrations/filebrowser/reverse-share';
        $this->postJson($url, $data)->assertStatus(401);
        $response = $this->postJson($url, $data, ['X-Erugo-Api-Token' => self::TOKEN]);
        $response->assertOk()->assertJsonPath('data.invite.upload_speed_limit_kbps', 10000);
        $invite = ReverseShareInvite::findOrFail($response->json('data.invite.id'));
        $this->assertSame($this->owner->id, $invite->user_id);
        $this->assertNull($invite->guest_user_id);
        $this->assertSame($recipient->email, $invite->recipient_email);
        $guest = $this->postJson($url, array_merge($data, ['recipient_email' => 'newguest@example.com']), ['Authorization' => 'Bearer ' . self::TOKEN]);
        $guest->assertOk();
        $guestInvite = ReverseShareInvite::findOrFail($guest->json('data.invite.id'));
        $this->assertTrue((bool) User::findOrFail($guestInvite->guest_user_id)->is_guest);
    }

    public function test_integration_authentication_is_not_native_jwt_authentication(): void
    {
        Http::fake();
        $this->getJson('/api/app/v1/users/me', ['Authorization' => 'Bearer ' . self::TOKEN])->assertStatus(401);
        $jwt = JWTAuth::fromUser($this->owner);
        $this->convert([], ['X-Erugo-Api-Token' => '', 'Authorization' => 'Bearer ' . $jwt])->assertStatus(401);
        $this->convert([], ['X-Erugo-Api-Token' => '', 'Authorization' => ''])->assertStatus(401)
            ->assertJsonPath('message', 'Unauthorized (invalid API token)');
        config(['services.convertx.token' => null]);
        $this->convert()->assertStatus(500)->assertJsonPath('message', 'CONVERTX_INTEGRATION_TOKEN not configured on server');
        Http::assertNothingSent();
    }

    public function test_legacy_share_url_and_download_api_return_original_bytes_and_limit(): void
    {
        Http::fake([self::SCANNER => Http::response(['success' => true, 'data' => ['result' => [['is_infected' => false]]]])]);
        $created = $this->convert()->assertOk()->assertJsonPath('email_sent', false);
        $id = $created->json('data.share.long_id');
        $this->assertStringEndsWith('/shares/' . $id, $created->json('share_url'));
        $url = '/api/shares/' . $id . '/download';
        $this->call('HEAD', $url)->assertOk()->assertHeader('Content-Length', '15');
        $response = $this->get($url)->assertOk()->assertHeader('X-Erugo-Bandwidth-Limit', '625000');
        $this->assertSame('test conversion', $response->streamedContent());
        $range = $this->get($url, ['Range' => 'bytes=0-3'])->assertStatus(206)
            ->assertHeader('Content-Range', 'bytes 0-3/15');
        $this->assertSame('test', $range->streamedContent());
        $native = $this->get('/api/app/v1/shares/' . $id . '/download')->assertOk();
        $this->assertSame('test conversion', $native->streamedContent());
        Http::assertSentCount(1);
    }

    public function test_legacy_zero_limits_and_validation_response_are_unchanged(): void
    {
        Http::fake([self::SCANNER => Http::response(['success' => true, 'data' => ['result' => [['is_infected' => false]]]])]);
        $this->convert(['download_speed_limit_kbps' => -1])->assertStatus(422)
            ->assertJsonPath('message', 'Validation failed')->assertJsonStructure(['data' => ['errors' => ['download_speed_limit_kbps']]]);
        $response = $this->convert(['download_speed_limit_kbps' => 0])->assertOk()->assertJsonPath('data.share.download_speed_limit_kbps', 0);
        $this->assertNull(Share::findOrFail($response->json('data.share.id'))->download_speed_limit_kbps);
        Http::assertSentCount(1);
    }
    public function test_head_validator_does_not_consume_or_bypass_download_quota(): void
    {
        Http::fake([self::SCANNER => Http::response(['success'=>true,'data'=>['result'=>[['is_infected'=>false]]]])]);
        $created=$this->convert()->assertOk();
        $share=Share::findOrFail($created->json('data.share.id'));
        $share->download_limit=1; $share->save();
        $url='/api/shares/'.$share->long_id.'/download';
        $head=$this->call('HEAD',$url)->assertOk();
        $this->assertSame(0,(int)$share->fresh()->download_count);
        $get=$this->get($url,['Range'=>'bytes=2-4','If-Range'=>$head->headers->get('ETag')])->assertStatus(206);
        $this->assertSame('st ', $get->streamedContent());
        $this->assertSame(1,(int)$share->fresh()->download_count);
        $resumed=$this->get($url,['Range'=>'bytes=5-8','If-Range'=>$get->headers->get('ETag')])->assertStatus(206);
        $this->assertSame('conv',$resumed->streamedContent());
        $this->assertSame(1,(int)$share->fresh()->download_count);
        $this->assertNotEquals(206,$this->get($url,['Range'=>'bytes=5-8','If-Range'=>$head->headers->get('ETag')])->getStatusCode());
    }

}
