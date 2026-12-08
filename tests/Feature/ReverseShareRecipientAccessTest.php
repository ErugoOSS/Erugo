<?php

namespace Tests\Feature;

use App\Jobs\sendEmail;
use App\Models\File;
use App\Models\ReverseShareInvite;
use App\Models\Setting;
use App\Models\Share;
use App\Models\UploadSession;
use App\Models\User;
use App\Support\AuthTokens;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File as Filesystem;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/** A completed guest share must open from the requester's My Shares page. */
class ReverseShareRecipientAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $recipient;
    private array $cleanup = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
        Queue::fake();
        $this->recipient = $this->user('requester@example.com');
        config([
            'services.convertx.token' => 'private-share-test-integration',
            'services.convertx.user_id' => $this->recipient->id,
            'services.clamav.url' => null,
        ]);
        Setting::where('key', 'allow_reverse_shares')->update(['value' => 'true']);
    }

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $path) {
            if (is_dir($path)) Filesystem::deleteDirectory($path);
            elseif (is_file($path)) unlink($path);
        }
        parent::tearDown();
    }

    private function user(string $email): User
    {
        return User::createAccount(['name' => 'Test user', 'email' => $email, 'password' => 'password'],
            ['active' => true, 'admin' => true]);
    }

    private function freshRequest(): static
    {
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();
        $this->app['tymon.jwt.auth']->unsetToken();
        return $this;
    }

    private function login(User $user): array
    {
        $response = $this->freshRequest()->postJson('/api/auth/login', [
            'email' => $user->email, 'password' => 'password',
        ])->assertOk();
        return [$response->json('data.access_token'), $response->getCookie('refresh_token', false)->getValue()];
    }

    private function browser(string $cookie = ''): static
    {
        return $this->freshRequest()->withCredentials()->withUnencryptedCookie('refresh_token', $cookie);
    }

    private function completedGuestShare(): Share
    {
        $result = $this->freshRequest()->postJson('/api/integrations/filebrowser/reverse-share', [
            'recipient_name' => 'Guest uploader', 'recipient_email' => 'guest@example.com',
        ], ['X-Erugo-Api-Token' => 'private-share-test-integration'])->assertOk();
        $invite = ReverseShareInvite::findOrFail($result->json('data.invite.id'));
        $guestId = $invite->guest_user_id;
        $invitationToken = null;
        Queue::assertPushed(sendEmail::class, function (sendEmail $job) use (&$invitationToken) {
            $invitationToken = $job->mailableData['token'] ?? null;
            return $invitationToken !== null;
        });
        $accepted = $this->freshRequest()->postJson('/api/reverse-shares/accept', ['token' => $invitationToken])->assertOk();
        $uploadId = Str::random(16);
        $tempPath = 'uploads/' . $uploadId;
        if (!is_dir(storage_path('app/uploads'))) mkdir(storage_path('app/uploads'), 0750, true);
        $this->cleanup[] = storage_path('app/' . $tempPath);
        file_put_contents(storage_path('app/' . $tempPath), 'guest file');
        $file = File::create(['name' => 'guest.txt', 'size' => 10, 'type' => 'text/plain', 'share_id' => null,
            'temp_path' => $tempPath, 'full_path' => null]);
        UploadSession::create(['upload_id' => $uploadId, 'user_id' => $guestId, 'filename' => 'guest.txt',
            'filesize' => 10, 'filetype' => 'text/plain', 'total_chunks' => 1, 'chunks_received' => 1,
            'status' => 'complete', 'file_id' => $file->id]);
        $this->freshRequest()->postJson('/api/uploads/create-share-from-uploads', [
            'upload_id' => $uploadId, 'uploadIds' => [$uploadId], 'name' => 'Reverse share',
            'expiry_date' => now()->addDays(3)->toIso8601String(),
        ], ['Authorization' => 'Bearer ' . $accepted->json('data.access_token')])->assertOk();
        $share = Share::where('invite_id', $invite->id)->sole();
        $this->cleanup[] = $share->folderPath();
        $this->assertFalse((bool) $share->public);
        $this->assertNull($share->user_id);
        $this->assertNull(User::find($guestId));
        $this->assertNotNull($invite->fresh()->completed_at);
        return $share;
    }

    public function test_requester_opens_and_downloads_existing_private_guest_share_with_browser_cookie(): void
    {
        $share = $this->completedGuestShare();
        [$access, $cookie] = $this->login($this->recipient);
        $this->freshRequest()->getJson('/api/shares', ['Authorization' => 'Bearer ' . $access])
            ->assertOk()->assertJsonPath('data.shares.0.shared_with_me', true);
        $url = '/api/shares/' . $share->long_id;
        $this->browser($cookie)->getJson($url)->assertOk()->assertJsonPath('data.share.name', 'Reverse share')
            ->assertJsonPath('data.share.files.0.name', 'guest.txt');
        foreach ([$url . '/download', $url . '/download/file/guest.txt'] as $downloadUrl) {
            $download = $this->browser($cookie)->get($downloadUrl)->assertOk()->assertDownload('guest.txt');
            $this->assertSame('guest file', file_get_contents($download->baseResponse->getFile()->getPathname()));
        }
        // Native clients continue to use their existing Bearer-token path.
        $this->browser()->getJson('/api/app/v1/shares/' . $share->long_id, ['Authorization' => 'Bearer ' . $access])->assertOk();
        // Guest completion did not turn the share into a public link.
        $this->browser()->getJson($url)->assertNotFound();
    }

    public function test_invalid_missing_wrong_account_and_revoked_cookies_do_not_expose_private_files(): void
    {
        $share = $this->completedGuestShare();
        $url = '/api/shares/' . $share->long_id;
        [$access, $cookie] = $this->login($this->recipient);
        [, $otherCookie] = $this->login($this->user('another-admin@example.com'));
        foreach (['', 'not-a-token', $access, $otherCookie] as $invalid) {
            $this->browser($invalid)->getJson($url)->assertNotFound()->assertJsonPath('message', 'Share not found');
            $this->browser($invalid)->get($url . '/download')->assertRedirect('/shares/' . $share->long_id);
            $this->browser($invalid)->getJson($url . '/download/file/guest.txt')->assertForbidden();
        }
        $this->recipient->token_version = (int) $this->recipient->token_version + 1;
        $this->recipient->save();
        $this->browser($cookie)->getJson($url)->assertNotFound();
        [, $newCookie] = $this->login($this->recipient->fresh());
        $this->browser($newCookie)->getJson($url)->assertOk();
        $this->recipient->active = false;
        $this->recipient->save();
        $this->browser($newCookie)->getJson($url)->assertNotFound();
        $this->assertSame(0, $share->fresh()->download_count);
    }

    public function test_private_share_access_obeys_new_two_factor_policy_and_sso_exemption(): void
    {
        $share = $this->completedGuestShare();
        $url = '/api/shares/' . $share->long_id;
        [, $cookie] = $this->login($this->recipient);
        $this->browser($cookie)->getJson($url)->assertOk();
        Setting::where('key', 'mfa_required_for')->update(['value' => 'everyone']);
        app(SettingsService::class)->clearCache();
        $this->browser($cookie)->getJson($url)->assertNotFound();
        $this->freshRequest();
        $sso = AuthTokens::issueRefreshToken($this->recipient->fresh(), 1440, true);
        $this->browser($sso)->getJson($url)->assertOk();
    }
}
