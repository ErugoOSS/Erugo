<?php

namespace Tests\Feature;

use App\Jobs\sendEmail;
use App\Models\ReverseShareInvite;
use App\Models\Setting;
use App\Models\UploadSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Test the real legacy integration invitation, guest token and tusd hook. */
class TusdGuestAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    private const HOOK_KEY = 'test-hook-key';
    private const INTEGRATION_KEY = 'test-integration-key';

    private function freshRequest(): static
    {
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();
        $this->app['tymon.jwt.auth']->unsetToken();
        return $this;
    }

    private function hook(string $type, string $authorization, string $secret = self::HOOK_KEY)
    {
        return $this->freshRequest()->postJson('/api/tusd-hooks', [
            'Type' => $type,
            'Event' => [
                'Upload' => [
                    'ID' => $type === 'post-create' ? '0123456789abcdef0123456789abcdef' : '',
                    'Size' => 68,
                    'MetaData' => ['filename' => 'test.txt', 'filetype' => 'text/plain'],
                ],
                'HTTPRequest' => ['Header' => ['Authorization' => [$authorization]]],
            ],
        ], ['Hook-Secret' => $secret]);
    }

    public function test_filebrowser_guest_can_start_upload_with_single_bearer_token(): void
    {
        Cache::flush();
        $this->seed();
        Queue::fake();
        Setting::where('key', 'allow_reverse_shares')->update(['value' => 'true']);
        $sender = User::createAccount([
            'name' => 'Sender', 'email' => 'sender@example.com', 'password' => 'password',
        ], ['active' => true]);
        config([
            'services.convertx.token' => self::INTEGRATION_KEY,
            'services.convertx.user_id' => $sender->id,
            'services.tusd.hook_secret' => self::HOOK_KEY,
        ]);
        $created = $this->postJson('/api/integrations/filebrowser/reverse-share', [
            'recipient_name' => 'Guest', 'recipient_email' => 'guest@example.com',
        ], ['X-Erugo-Api-Token' => self::INTEGRATION_KEY])->assertOk();
        $invite = ReverseShareInvite::findOrFail($created->json('data.invite.id'));
        $token = null;
        Queue::assertPushed(sendEmail::class, function (sendEmail $job) use (&$token) {
            $token = $job->mailableData['token'] ?? null;
            return $token !== null;
        });
        $accepted = $this->freshRequest()->postJson('/api/reverse-shares/accept', ['token' => $token])->assertOk();
        $access = $accepted->json('data.access_token');
        $this->assertNotEmpty($access);
        $bearer = 'Bearer ' . $access;

        // The exact malformed r2 browser header must still be rejected.
        $this->hook('pre-create', $bearer . ', ' . $bearer)->assertStatus(401)
            ->assertJsonPath('message', 'Unauthorized: Invalid token');
        $this->hook('pre-create', $bearer, 'wrong-key')->assertStatus(403);
        $this->hook('pre-create', 'Bearer ' . self::INTEGRATION_KEY)->assertStatus(401);
        $this->assertSame(0, UploadSession::count());

        // The r3 header is valid and ownership stays with the guest.
        $this->hook('pre-create', $bearer)->assertOk()->assertJsonPath('ok', true);
        $this->hook('post-create', $bearer)->assertOk()->assertJsonPath('ok', true);
        $this->assertDatabaseHas('upload_sessions', [
            'upload_id' => '0123456789abcdef0123456789abcdef',
            'user_id' => $invite->guest_user_id, 'filesize' => 68, 'status' => 'pending',
        ]);
        $this->assertNull($invite->fresh()->used_at);
    }
}
