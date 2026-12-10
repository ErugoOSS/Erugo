<?php

namespace Tests\Feature;

use App\Jobs\sendEmail;
use App\Mail\shareAccessCodeMail;
use App\Mail\shareCreatedMail;
use App\Models\File;
use App\Models\Share;
use App\Models\User;
use App\Support\AuthTokens;
use App\Support\ShareRecipientAccess;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Shares only their recipients can download (issue #374): a recipient proves
 * the address with the link in their email or a code sent to it, and nobody
 * else gets past the share page.
 */
class RecipientsOnlyShareTest extends TestCase
{
    use RefreshDatabase;

    private array $cleanup = [];
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
        Queue::fake();
        $this->owner = $this->makeUser('owner@example.com');
    }

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $folder) {
            array_map('unlink', glob($folder . '/*'));
            @rmdir($folder);
        }
        parent::tearDown();
    }

    private function makeUser(string $email, array $extra = []): User
    {
        return User::createAccount(['name' => 'Test User', 'email' => $email, 'password' => 'password'], ['active' => true] + $extra);
    }

    private function makeShare(array $recipients = ['anna@example.com'], array $attributes = []): Share
    {
        $path = 'test/' . $this->owner->id . '/' . uniqid();
        $folder = storage_path('app/shares/' . $path);
        mkdir($folder, 0750, true);
        file_put_contents($folder . '/contract.txt', 'signed');
        $this->cleanup[] = $folder;

        $share = Share::create(array_merge([
            'user_id' => $this->owner->id,
            'name' => 'Contract',
            'path' => $path,
            'long_id' => 'share-' . uniqid(),
            'size' => 6,
            'file_count' => 1,
            'download_count' => 0,
            'require_email' => true,
            'expires_at' => Carbon::now()->addDays(7),
            'status' => 'ready',
        ], $attributes));
        File::create(['share_id' => $share->id, 'name' => 'contract.txt', 'original_name' => 'contract.txt', 'type' => 'text/plain', 'size' => 6]);
        foreach ($recipients as $email) {
            $share->recipients()->create(['email' => $email, 'name' => 'Anna']);
        }

        return $share->fresh();
    }

    /** The code from the last access-code email to $email. */
    private function sentCode(string $email): ?string
    {
        $code = null;
        Queue::assertPushed(sendEmail::class, function (sendEmail $job) use (&$code, $email) {
            if ($job->mailableClass === shareAccessCodeMail::class && $job->to === $email) {
                $code = $job->mailableData['code'];
            }
            return true;
        });

        return $code;
    }

    public function test_the_share_page_shows_nothing_without_proof(): void
    {
        $share = $this->makeShare();

        $this->getJson("/api/shares/{$share->long_id}")
            ->assertOk()
            ->assertJsonPath('data.share.locked', true)
            ->assertJsonPath('data.share.recipients_only', true)
            ->assertJsonPath('data.share.recipient_verified', false)
            ->assertJsonPath('data.share.password_protected', false)
            ->assertJsonMissingPath('data.share.name')
            ->assertJsonMissingPath('data.share.files');
    }

    public function test_the_personal_link_opens_the_share_and_its_download(): void
    {
        $share = $this->makeShare();
        $token = ShareRecipientAccess::personalToken($share, 'anna@example.com');

        $this->getJson("/api/shares/{$share->long_id}", ['X-Share-Access' => $token])
            ->assertOk()
            ->assertJsonPath('data.share.name', 'Contract');

        $this->post("/api/shares/{$share->long_id}/download", ['access' => $token])->assertOk();
        $this->assertSame(1, $share->fresh()->download_count);
    }

    public function test_downloads_without_proof_are_refused(): void
    {
        $share = $this->makeShare();

        $this->get("/api/shares/{$share->long_id}/download")
            ->assertRedirect("/shares/{$share->long_id}?error=verification_required");
        $this->get("/api/shares/{$share->long_id}/download/file/contract.txt")->assertForbidden();
        $this->get("/shares/{$share->long_id}/contract.txt")
            ->assertRedirect("/shares/{$share->long_id}?error=verification_required");
        $this->assertSame(0, $share->fresh()->download_count);
    }

    public function test_a_token_for_another_share_or_a_forged_one_does_not_work(): void
    {
        $share = $this->makeShare();
        $other = $this->makeShare();
        $otherToken = ShareRecipientAccess::personalToken($other, 'anna@example.com');
        [$email, $expires, $signature] = explode('.', ShareRecipientAccess::personalToken($share, 'anna@example.com'));
        $forged = rtrim(strtr(base64_encode('mallory@example.com'), '+/', '-_'), '=') . '.' . $expires . '.' . $signature;

        foreach ([$otherToken, $forged, 'garbage', ''] as $token) {
            $this->getJson("/api/shares/{$share->long_id}", ['X-Share-Access' => $token])
                ->assertJsonPath('data.share.locked', true);
        }
    }

    public function test_a_recipient_gets_in_with_an_emailed_code(): void
    {
        $share = $this->makeShare();

        $this->postJson("/api/shares/{$share->long_id}/access/code", ['email' => 'Anna@Example.com'])->assertOk();
        $code = $this->sentCode('anna@example.com');
        $this->assertNotNull($code);

        $token = $this->postJson("/api/shares/{$share->long_id}/access/verify", ['email' => 'anna@example.com', 'code' => $code])
            ->assertOk()
            ->json('data.access');

        $this->getJson("/api/shares/{$share->long_id}", ['X-Share-Access' => $token])
            ->assertJsonPath('data.share.name', 'Contract');

        // A code works once.
        $this->postJson("/api/shares/{$share->long_id}/access/verify", ['email' => 'anna@example.com', 'code' => $code])
            ->assertUnauthorized();
    }

    public function test_asking_for_a_code_does_not_reveal_who_the_recipients_are(): void
    {
        $share = $this->makeShare();

        $recipient = $this->postJson("/api/shares/{$share->long_id}/access/code", ['email' => 'anna@example.com'])->assertOk()->json();
        $stranger = $this->postJson("/api/shares/{$share->long_id}/access/code", ['email' => 'mallory@example.com'])->assertOk()->json();

        $this->assertSame($recipient, $stranger);
        $this->assertNull($this->sentCode('mallory@example.com'));
    }

    public function test_a_code_dies_after_five_wrong_guesses(): void
    {
        $share = $this->makeShare();
        $this->postJson("/api/shares/{$share->long_id}/access/code", ['email' => 'anna@example.com']);
        $code = $this->sentCode('anna@example.com');
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($i = 0; $i < 5; $i++) {
            $this->postJson("/api/shares/{$share->long_id}/access/verify", ['email' => 'anna@example.com', 'code' => $wrong])
                ->assertUnauthorized();
        }

        $this->postJson("/api/shares/{$share->long_id}/access/verify", ['email' => 'anna@example.com', 'code' => $code])
            ->assertUnauthorized();
    }

    public function test_an_address_gets_only_a_few_codes_an_hour(): void
    {
        $share = $this->makeShare();

        for ($i = 0; $i < 5; $i++) {
            $this->postJson("/api/shares/{$share->long_id}/access/code", ['email' => 'anna@example.com'])->assertOk();
        }

        $sent = 0;
        Queue::assertPushed(sendEmail::class, function (sendEmail $job) use (&$sent) {
            $sent += $job->mailableClass === shareAccessCodeMail::class ? 1 : 0;
            return true;
        });
        $this->assertSame(3, $sent);
    }

    public function test_one_ip_address_can_only_ask_so_often(): void
    {
        $share = $this->makeShare();

        for ($i = 0; $i < 20; $i++) {
            $this->postJson("/api/shares/{$share->long_id}/access/code", ['email' => "someone{$i}@example.com"])->assertOk();
        }

        $this->postJson("/api/shares/{$share->long_id}/access/code", ['email' => 'anna@example.com'])
            ->assertStatus(429)
            ->assertHeader('Retry-After');
    }

    public function test_removing_a_recipient_ends_their_access(): void
    {
        $share = $this->makeShare(['anna@example.com', 'ben@example.com']);
        $token = ShareRecipientAccess::personalToken($share, 'anna@example.com');
        $anna = $share->recipients()->where('email', 'anna@example.com')->first();

        $this->actingAs($this->owner, 'api')
            ->deleteJson("/api/shares/{$share->id}/recipients/{$anna->id}")
            ->assertOk();
        $this->app['auth']->forgetGuards();

        $this->getJson("/api/shares/{$share->long_id}", ['X-Share-Access' => $token])
            ->assertJsonPath('data.share.locked', true);
    }

    public function test_the_owner_signed_in_on_this_browser_sees_the_share(): void
    {
        $share = $this->makeShare();
        $cookie = AuthTokens::issueRefreshToken($this->owner, 60);

        $this->withCredentials()->withUnencryptedCookie('refresh_token', $cookie)
            ->getJson("/api/shares/{$share->long_id}")
            ->assertJsonPath('data.share.name', 'Contract');
    }

    public function test_an_admin_is_not_let_in(): void
    {
        $share = $this->makeShare();
        $admin = $this->makeUser('admin2@example.com', ['admin' => true]);
        $cookie = AuthTokens::issueRefreshToken($admin, 60);

        $this->withCredentials()->withUnencryptedCookie('refresh_token', $cookie)
            ->getJson("/api/shares/{$share->long_id}")
            ->assertJsonPath('data.share.locked', true);
        $this->actingAs($admin, 'api')->getJson("/api/shares/{$share->id}/recipients")->assertNotFound();
    }

    public function test_thumbnails_need_the_token_from_the_share_page(): void
    {
        $share = $this->makeShare();
        $png = (string) (new \Intervention\Image\ImageManager(new \Intervention\Image\Drivers\Imagick\Driver()))->create(40, 40)->fill('ff0000')->toPng();
        file_put_contents(storage_path('app/shares/' . $share->path . '/photo.png'), $png);
        $photo = File::create(['share_id' => $share->id, 'name' => 'photo.png', 'original_name' => 'photo.png', 'type' => 'image/png', 'size' => strlen($png)]);
        $this->cleanup[] = storage_path('app/shares/thumbs/' . $share->id);

        $this->get("/api/shares/{$share->long_id}/files/{$photo->id}/thumb")->assertNotFound();

        $files = $this->getJson("/api/shares/{$share->long_id}", ['X-Share-Access' => ShareRecipientAccess::personalToken($share, 'anna@example.com')])
            ->json('data.share.files');
        $url = collect($files)->firstWhere('name', 'photo.png')['thumbnail_url'];
        $this->assertStringContainsString('?t=', $url);
        $this->get($url)->assertOk();

        // The token names Anna, so it stops working once she's removed
        $share->recipients()->where('email', 'anna@example.com')->delete();
        $this->get($url)->assertNotFound();
    }

    public function test_an_admin_cannot_get_the_files_another_way(): void
    {
        $share = $this->makeShare();
        $admin = $this->makeUser('admin2@example.com', ['admin' => true]);
        $file = $share->files()->first();

        $this->actingAs($admin, 'api')->postJson("/api/shares/{$share->id}/clone")->assertUnauthorized();
        $this->actingAs($admin, 'api')->get("/api/app/v1/shares/{$share->id}/files/{$file->id}/thumb")->assertForbidden();
    }

    public function test_asking_for_more_codes_does_not_break_the_one_already_sent(): void
    {
        $share = $this->makeShare();
        $this->postJson("/api/shares/{$share->long_id}/access/code", ['email' => 'anna@example.com']);
        $first = $this->sentCode('anna@example.com');

        // Someone else asks for codes for Anna's address, from other addresses
        foreach (['10.0.0.2', '10.0.0.3'] as $ip) {
            for ($i = 0; $i < 3; $i++) {
                $this->withServerVariables(['REMOTE_ADDR' => $ip])
                    ->postJson("/api/shares/{$share->long_id}/access/code", ['email' => 'anna@example.com'])->assertOk();
            }
        }

        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->postJson("/api/shares/{$share->long_id}/access/verify", ['email' => 'anna@example.com', 'code' => $first])
            ->assertOk()
            ->assertJsonStructure(['data' => ['access']]);
    }

    public function test_one_ip_using_up_its_codes_leaves_the_recipient_theirs(): void
    {
        $share = $this->makeShare();
        for ($i = 0; $i < 3; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.9'])
                ->postJson("/api/shares/{$share->long_id}/access/code", ['email' => 'anna@example.com']);
        }
        Queue::fake();

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
            ->postJson("/api/shares/{$share->long_id}/access/code", ['email' => 'anna@example.com'])->assertOk();
        $this->assertNotNull($this->sentCode('anna@example.com'));
    }

    public function test_addresses_are_not_dropped_without_a_word(): void
    {
        $share = $this->makeShare([]);
        $this->actingAs($this->owner, 'api')
            ->postJson("/api/shares/{$share->id}/recipients", ['email' => 'müller@example.com'])
            ->assertOk()
            ->assertJsonPath('data.recipients.0.email', 'müller@example.com');

        $many = array_map(fn ($i) => ['name' => "R$i", 'email' => "r$i@example.com"], range(1, 51));
        $this->actingAs($this->owner, 'api')
            ->postJson('/api/uploads/create-share-from-uploads', [
                'upload_id' => 'x', 'uploadIds' => ['x'], 'expiry_date' => now()->addDay()->toIso8601String(),
                'recipients' => $many,
            ])->assertStatus(422)
            ->assertJsonPath('message', 'A share can have at most 50 recipients');
    }

    public function test_the_share_email_carries_the_personal_link(): void
    {
        $share = $this->makeShare();
        $token = ShareRecipientAccess::personalToken($share, 'anna@example.com');

        $html = (new shareCreatedMail($this->owner, $share, ['name' => 'Anna', 'email' => 'anna@example.com'], $token))->render();
        $this->assertStringContainsString('/shares/' . $share->long_id . '?r=' . $token, $html);

        $plain = (new shareCreatedMail($this->owner, $share, ['name' => 'Anna', 'email' => 'anna@example.com']))->render();
        $this->assertStringNotContainsString('?r=', $plain);
    }

    public function test_a_customised_share_email_is_carried_over_with_the_personal_link(): void
    {
        $dir = storage_path('templates/emails');
        @mkdir($dir, 0755, true);
        $old = $dir . '/shareCreatedMail.twig';
        $new = $dir . '/shareCreatedMailV2.twig';
        @unlink($new);
        file_put_contents($old, "{% extends 'emails.layout' %}{% block content %}Hallo!{% endblock %}{% block action_url %}{{ settings.application_url }}/shares/{{ share.long_id }}{% endblock %}");

        try {
            (require database_path('migrations/2026_12_10_000001_carry_custom_share_created_template.php'))->up();
            $content = file_get_contents($new);
            $this->assertStringContainsString('Hallo!', $content);
            $this->assertStringContainsString('?r={{ access_token }}', $content);
        } finally {
            @unlink($old);
            @unlink($new);
        }
    }

    public function test_a_password_is_still_needed_on_top(): void
    {
        $share = $this->makeShare(['anna@example.com'], ['password' => bcrypt('secret')]);
        $token = ShareRecipientAccess::personalToken($share, 'anna@example.com');

        $this->getJson("/api/shares/{$share->long_id}", ['X-Share-Access' => $token])
            ->assertJsonPath('data.share.locked', true)
            ->assertJsonPath('data.share.recipient_verified', true)
            ->assertJsonPath('data.share.password_protected', true);
        $this->getJson("/api/shares/{$share->long_id}", ['X-Share-Access' => $token, 'X-Share-Password' => 'secret'])
            ->assertJsonPath('data.share.name', 'Contract');
    }

    public function test_app_api_needs_the_same_proof(): void
    {
        $share = $this->makeShare();
        $token = ShareRecipientAccess::personalToken($share, 'anna@example.com');

        $this->getJson("/api/app/v1/shares/{$share->long_id}")
            ->assertJsonPath('code', 'SHARE_RECIPIENT_VERIFICATION_REQUIRED')
            ->assertJsonMissingPath('data.share.name');
        $this->get("/api/app/v1/shares/{$share->long_id}/download")->assertForbidden();
        $this->get("/api/app/v1/shares/{$share->long_id}/files/contract.txt")->assertForbidden();

        $this->get("/api/app/v1/shares/{$share->long_id}/download", ['X-Share-Access' => $token])->assertOk();
        $this->actingAs($this->owner, 'api')->getJson("/api/app/v1/shares/{$share->long_id}")
            ->assertJsonPath('data.share.name', 'Contract');
    }

    public function test_only_recipients_needs_a_recipient(): void
    {
        $this->actingAs($this->owner, 'api')
            ->postJson('/api/uploads/create-share-from-uploads', [
                'upload_id' => 'x', 'uploadIds' => ['x'], 'expiry_date' => now()->addDay()->toIso8601String(),
                'recipients_only' => true, 'recipients' => [['name' => 'No address', 'email' => '']],
            ])->assertStatus(422)
            ->assertJsonPath('message', 'Add at least one recipient to let only recipients download');

        $this->actingAs($this->owner, 'api')
            ->postJson('/api/app/v1/uploads/create-share', ['upload_ids' => ['x'], 'recipients_only' => true])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Add at least one recipient to let only recipients download');
    }

    public function test_the_owner_manages_recipients_and_new_ones_get_a_personal_link(): void
    {
        $share = $this->makeShare(['anna@example.com']);
        $this->actingAs($this->owner, 'api');

        $this->postJson("/api/shares/{$share->id}/recipients", ['email' => 'Ben@Example.com', 'name' => 'Ben'])
            ->assertOk()
            ->assertJsonCount(2, 'data.recipients')
            ->assertJsonPath('data.recipients.1.email', 'ben@example.com');

        Queue::assertPushed(sendEmail::class, function (sendEmail $job) use ($share) {
            return $job->mailableClass === shareCreatedMail::class
                && $job->to === 'ben@example.com'
                && ShareRecipientAccess::verifiedEmail($share, $job->mailableData['accessToken']) === 'ben@example.com';
        });

        // The last recipient can't go while only recipients may download.
        $ids = collect($this->getJson("/api/shares/{$share->id}/recipients")->json('data.recipients'))->pluck('id');
        $this->deleteJson("/api/shares/{$share->id}/recipients/{$ids[0]}")->assertOk();
        $this->deleteJson("/api/shares/{$share->id}/recipients/{$ids[1]}")->assertStatus(422);

        $this->postJson("/api/shares/{$share->id}/recipients-only", ['enabled' => false])
            ->assertOk()->assertJsonPath('data.recipients_only', false);
        $this->deleteJson("/api/shares/{$share->id}/recipients/{$ids[1]}")->assertOk();
        $this->postJson("/api/shares/{$share->id}/recipients-only", ['enabled' => true])->assertStatus(422);
    }

    public function test_someone_else_cannot_see_or_change_the_recipients(): void
    {
        $share = $this->makeShare();
        $other = $this->makeUser('other@example.com');

        $this->actingAs($other, 'api')->getJson("/api/shares/{$share->id}/recipients")->assertNotFound();
        $this->actingAs($other, 'api')->postJson("/api/shares/{$share->id}/recipients", ['email' => 'me@example.com'])->assertNotFound();
        $this->actingAs($other, 'api')->postJson("/api/shares/{$share->id}/recipients-only", ['enabled' => false])->assertNotFound();
        $this->assertTrue($share->fresh()->isRecipientsOnly());
    }

    public function test_an_ordinary_share_is_unaffected(): void
    {
        $share = $this->makeShare([], ['require_email' => false]);

        $this->getJson("/api/shares/{$share->long_id}")->assertJsonPath('data.share.name', 'Contract');
        $this->post("/api/shares/{$share->long_id}/download")->assertOk();
        $this->postJson("/api/shares/{$share->long_id}/access/code", ['email' => 'anna@example.com'])->assertOk();
        $this->assertNull($this->sentCode('anna@example.com'));
    }
}
