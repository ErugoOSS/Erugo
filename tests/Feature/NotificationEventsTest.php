<?php

namespace Tests\Feature;

use App\Jobs\ComputeFileChecksums;
use App\Jobs\RecalculatePhysicalStorage;
use App\Jobs\sendEmail;
use App\Jobs\SendChannelNotification;
use App\Jobs\sendExpiryWarningEmails;
use App\Models\File;
use App\Models\NotificationChannel;
use App\Models\ReverseShareInvite;
use App\Models\Setting;
use App\Models\Share;
use App\Models\UploadSession;
use App\Models\User;
use App\Services\Notifications\AddressGuard;
use App\Services\Notifications\ChannelSender;
use App\Services\Notifications\NotificationEvents;
use App\Services\SettingsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as SentRequest;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * The four events: that each one reaches the right channels, and what each
 * type of channel is sent.
 */
class NotificationEventsTest extends TestCase
{
    use RefreshDatabase;

    private array $cleanup = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();

        Http::fake(['*' => Http::response('', 200)]);
        // These run after a share is made and have nothing to do with this.
        Bus::fake([ComputeFileChecksums::class, RecalculatePhysicalStorage::class, sendEmail::class]);

        AddressGuard::$resolver = fn (string $host) => str_ends_with($host, '.example.com') ? ['93.184.216.34'] : [];
        Setting::where('key', 'application_url')->update(['value' => 'https://files.example.com']);
        Setting::where('key', 'allow_reverse_shares')->update(['value' => 'true']);
    }

    protected function tearDown(): void
    {
        AddressGuard::$resolver = null;
        foreach ($this->cleanup as $path) {
            @unlink($path);
        }
        foreach (Share::all() as $share) {
            $dir = storage_path('app/shares/' . $share->path);
            array_map('unlink', glob($dir . '/*') ?: []);
            @rmdir($dir);
            @rmdir(dirname($dir));
        }
        parent::tearDown();
    }

    private function user(array $flags = [], string $name = 'Owner'): User
    {
        return User::createAccount([
            'name' => $name,
            'email' => strtolower($name) . Str::random(6) . '@example.com',
            'password' => 'password',
        ], $flags + ['active' => true]);
    }

    private function channel(?User $owner, string $host, array $attrs = [], array $config = []): NotificationChannel
    {
        $channel = new NotificationChannel($attrs + [
            'name' => $host,
            'type' => 'webhook',
            'config' => $config + ['url' => "https://{$host}.example.com/hook"],
            'events' => NotificationEvents::ALL,
            'enabled' => true,
        ]);
        $channel->user_id = $owner?->id;
        $channel->save();

        return $channel;
    }

    /** A share with one real file on disk, so it can be downloaded and cloned. */
    private function share(?User $owner, array $attrs = []): Share
    {
        $longId = 'share-' . Str::random(8);
        $path = ($owner?->id ?? 0) . '/' . $longId;
        $dir = storage_path('app/shares/' . $path);
        mkdir($dir, 0755, true);
        file_put_contents($dir . '/a.txt', str_repeat('a', 5000));

        $share = Share::create($attrs + [
            'user_id' => $owner?->id,
            'name' => 'Holiday photos',
            'path' => $path,
            'long_id' => $longId,
            'size' => 5000,
            'file_count' => 1,
            'expires_at' => now()->addDays(7),
            'status' => 'ready',
        ]);
        File::create([
            'name' => 'a.txt',
            'original_name' => 'a.txt',
            'size' => 5000,
            'type' => 'text/plain',
            'share_id' => $share->id,
            'full_path' => null,
            'storage_id' => (string) Str::uuid(),
        ]);

        return $share->fresh(['files']);
    }

    /** A finished tusd upload owned by $user, as the post-finish hook leaves it. */
    private function upload(User $user): string
    {
        $uploadId = Str::random(16);
        $tempPath = 'uploads/' . $uploadId;
        if (!is_dir(storage_path('app/uploads'))) {
            mkdir(storage_path('app/uploads'), 0755, true);
        }
        file_put_contents(storage_path('app/' . $tempPath), 'file body!');
        $this->cleanup[] = storage_path('app/' . $tempPath);

        $file = File::create([
            'name' => 'file.txt',
            'size' => 10,
            'type' => 'text/plain',
            'share_id' => null,
            'temp_path' => $tempPath,
            'full_path' => null,
        ]);

        UploadSession::create([
            'upload_id' => $uploadId,
            'user_id' => $user->id,
            'filename' => 'file.txt',
            'filesize' => 10,
            'filetype' => 'text/plain',
            'total_chunks' => 1,
            'chunks_received' => 1,
            'status' => 'complete',
            'file_id' => $file->id,
        ]);

        return $uploadId;
    }

    private function bearer(User $user): array
    {
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();
        $this->app['tymon.jwt.auth']->unsetToken();

        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user->fresh())];
    }

    private function createShareOnWeb(User $user, string $name = 'Holiday photos')
    {
        $uploadId = $this->upload($user);

        return $this->postJson('/api/uploads/create-share-from-uploads', [
            'upload_id' => $uploadId,
            'uploadIds' => [$uploadId],
            'name' => $name,
            'expiry_date' => Carbon::now()->addDays(3)->toIso8601String(),
        ], $this->bearer($user));
    }

    private function createShareInApp(User $user, string $name = 'Holiday photos')
    {
        return $this->postJson('/api/app/v1/uploads/create-share', [
            'upload_ids' => [$this->upload($user)],
            'name' => $name,
        ], $this->bearer($user));
    }

    private function setting(string $key, string $value): void
    {
        Setting::where('key', $key)->update(['value' => $value]);
        app(SettingsService::class)->clearCache();
    }

    /**
     * The events each host was sent, as host => [event, ...].
     *
     * @return array<string, list<string>>
     */
    private function received(): array
    {
        $out = [];
        foreach (Http::recorded() as [$request]) {
            $host = explode('.', parse_url($request->url(), PHP_URL_HOST))[0];
            $out[$host][] = $request->header('X-Erugo-Event')[0] ?? '?';
        }
        ksort($out);

        return $out;
    }

    /** The one request sent to this host. */
    private function sentTo(string $host): SentRequest
    {
        $matches = Http::recorded(fn (SentRequest $request) => str_contains($request->url(), "//{$host}.example.com"));
        $this->assertCount(1, $matches, "expected one request to {$host}");

        return $matches->first()[0];
    }

    public function test_a_new_share_goes_to_the_owners_channels_and_the_server_wide_ones(): void
    {
        $owner = $this->user();
        $someoneElse = $this->user([], 'Other');

        $this->channel($owner, 'mine');
        $this->channel(null, 'everyone');
        $this->channel($someoneElse, 'theirs');
        $this->channel($owner, 'off', ['enabled' => false]);
        $this->channel($owner, 'downloads-only', ['events' => ['share.downloaded']]);

        $this->createShareOnWeb($owner)->assertOk();

        $this->assertSame(['everyone' => ['share.created'], 'mine' => ['share.created']], $this->received());
        $this->assertSame('ok', NotificationChannel::where('name', 'mine')->value('last_status'));
        $this->assertNull(NotificationChannel::where('name', 'theirs')->value('last_status'));
    }

    public function test_one_job_is_queued_for_each_channel(): void
    {
        Queue::fake([SendChannelNotification::class]);
        $owner = $this->user();
        $mine = $this->channel($owner, 'mine');
        $everyone = $this->channel(null, 'everyone');
        $this->channel($this->user([], 'Other'), 'theirs');

        NotificationEvents::shareCreated($this->share($owner));

        Queue::assertPushed(SendChannelNotification::class, 2);
        $ids = [];
        $deliveries = [];
        Queue::assertPushed(SendChannelNotification::class, function (SendChannelNotification $job) use (&$ids, &$deliveries) {
            $ids[] = $job->channelId;
            $deliveries[] = $job->deliveryId;
            return $job->message['event'] === 'share.created' && $job->tries === 3;
        });
        sort($ids);
        $this->assertSame([$mine->id, $everyone->id], $ids);
        $this->assertCount(2, array_unique($deliveries));
        Http::assertNothingSent();
    }

    public function test_a_share_made_in_the_mobile_app_raises_the_event(): void
    {
        $owner = $this->user();
        $this->channel($owner, 'mine');

        $this->createShareInApp($owner)->assertOk();

        $this->assertSame(['mine' => ['share.created']], $this->received());
    }

    public function test_cloning_a_share_raises_share_created_for_the_clone(): void
    {
        $owner = $this->user();
        $share = $this->share($owner);
        $this->channel($owner, 'mine');

        $cloneId = $this->actingAs($owner, 'api')->postJson("/api/shares/{$share->id}/clone", ['name' => 'Copy'])
            ->assertOk()->json('data.share.id');

        $request = $this->sentTo('mine');
        $this->assertSame('share.created', $request['event']);
        $this->assertSame($cloneId, $request['data']['share']['id']);
        $this->assertSame('Copy', $request['data']['share']['name']);
        $this->assertSame(1, $request['data']['share']['file_count']);
    }

    public function test_a_guest_upload_tells_the_person_who_sent_the_invite(): void
    {
        $sender = $this->user([], 'Sender');
        $this->channel($sender, 'sender');
        $this->channel(null, 'everyone');

        $this->actingAs($sender, 'api')->postJson('/api/reverse-shares/invite', [
            'recipient_name' => 'Gina Guest',
            'recipient_email' => 'gina@example.com',
        ])->assertSuccessful();
        $invite = ReverseShareInvite::firstOrFail();
        $guest = User::findOrFail($invite->guest_user_id);

        $this->createShareOnWeb($guest, 'Scans')->assertOk();

        $this->assertNotNull($invite->fresh()->completed_at);
        $this->assertSame([
            'everyone' => ['share.created', 'reverse_share.completed'],
            'sender' => ['share.created', 'reverse_share.completed'],
        ], $this->received());

        $completed = Http::recorded(fn (SentRequest $r) => str_contains($r->url(), 'sender.') && $r['event'] === 'reverse_share.completed')->first()[0];
        $this->assertSame('Scans', $completed['data']['share']['name']);
        $this->assertSame($sender->email, $completed['data']['user']['email']);
        $this->assertSame('Gina Guest', $completed['data']['invite']['recipient_name']);
        $this->assertSame('gina@example.com', $completed['data']['invite']['recipient_email']);
    }

    public function test_a_guest_upload_through_the_app_does_the_same(): void
    {
        $sender = $this->user([], 'Sender');
        $this->channel($sender, 'sender');

        $this->actingAs($sender, 'api')->postJson('/api/reverse-shares/invite', [
            'recipient_name' => 'Gina Guest',
            'recipient_email' => 'gina@example.com',
        ])->assertSuccessful();
        $guest = User::findOrFail(ReverseShareInvite::firstOrFail()->guest_user_id);

        $this->createShareInApp($guest, 'Scans')->assertOk();

        $this->assertSame(['sender' => ['share.created', 'reverse_share.completed']], $this->received());
    }

    public function test_a_user_who_uploads_for_an_invite_keeps_the_share_and_the_sender_is_told(): void
    {
        $sender = $this->user([], 'Sender');
        $uploader = $this->user([], 'Uploader');
        $this->channel($sender, 'sender');
        $this->channel($uploader, 'uploader');

        $invite = ReverseShareInvite::create([
            'user_id' => $sender->id,
            'guest_user_id' => $uploader->id,
            'recipient_name' => $uploader->name,
            'recipient_email' => $uploader->email,
            'expires_at' => now()->addDays(7),
        ]);
        $invite->markAsUsed();

        $this->createShareOnWeb($uploader)->assertOk();

        $this->assertSame([
            'sender' => ['reverse_share.completed'],
            'uploader' => ['share.created'],
        ], $this->received());
    }

    public function test_downloads_raise_the_event_once_a_minute_for_a_share_even_with_the_email_off(): void
    {
        $owner = $this->user();
        $share = $this->share($owner);
        $this->channel($owner, 'mine');
        $this->setting('emails_share_downloaded_enabled', 'false');

        // Anyone with the link can download over and over. Only the first
        // in a minute is passed on, so the queue can't be filled that way.
        $this->get("/api/shares/{$share->long_id}/download")->assertOk();
        $this->get("/api/shares/{$share->long_id}/download")->assertOk();

        $this->assertSame(['mine' => ['share.downloaded']], $this->received());

        $this->travel(NotificationEvents::DOWNLOAD_INTERVAL + 1)->seconds();
        $second = $this->get("/api/app/v1/shares/{$share->long_id}/download")->assertOk();

        $this->assertSame(['mine' => ['share.downloaded', 'share.downloaded']], $this->received());
        Bus::assertNotDispatched(sendEmail::class);

        // The later one carries the count as it is by then.
        $counts = Http::recorded()->map(fn ($pair) => $pair[0]['data']['share']['download_count'])->all();
        $this->assertSame([1, 3], $counts);

        // Carrying on a broken download isn't a new one.
        $this->get("/api/shares/{$share->long_id}/download", [
            'Range' => 'bytes=2000-',
            'If-Range' => $second->headers->get('ETag'),
        ])->assertStatus(206);
        $this->assertSame(2, Http::recorded()->count());
        $this->assertSame(3, (int) $share->fresh()->download_count);
    }

    public function test_a_download_refused_by_the_limit_raises_nothing(): void
    {
        $owner = $this->user();
        $share = $this->share($owner, ['download_limit' => 1]);
        $this->channel($owner, 'mine');

        $this->get("/api/shares/{$share->long_id}/download")->assertOk();
        $this->get("/api/shares/{$share->long_id}/download")->assertRedirect();

        $this->assertSame(['mine' => ['share.downloaded']], $this->received());
    }

    public function test_a_download_of_a_guests_share_tells_the_person_who_sent_the_invite(): void
    {
        $sender = $this->user([], 'Sender');
        $invite = ReverseShareInvite::create([
            'user_id' => $sender->id,
            'recipient_name' => 'Guest',
            'recipient_email' => 'guest@example.com',
            'expires_at' => now()->addDays(7),
        ]);
        $share = $this->share(null);
        $share->invite_id = $invite->id;
        $share->save();
        $this->channel($sender, 'sender');

        NotificationEvents::shareDownloaded($share->fresh());

        $this->assertSame($sender->email, $this->sentTo('sender')['data']['user']['email']);
    }

    public function test_a_channel_that_cannot_be_reached_does_not_break_the_download(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn () => throw new ConnectionException('cURL error 7: connection refused to 10.9.8.7'));

        $owner = $this->user();
        $share = $this->share($owner);
        $channel = $this->channel($owner, 'mine');

        $this->get("/api/shares/{$share->long_id}/download")->assertOk();

        $this->assertSame(1, (int) $share->fresh()->download_count);
        $this->assertSame('failed', $channel->fresh()->last_status);
        // The owner isn't an admin, so no detail.
        $this->assertSame('Connection failed', $channel->fresh()->last_error);
    }

    public function test_the_job_never_throws(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response('nope', 500)]);
        $channel = $this->channel($this->user(), 'mine');
        $message = NotificationEvents::testMessage(null);

        (new SendChannelNotification($channel->id, $message, 'delivery-1'))->handle(app(ChannelSender::class));
        $this->assertSame('HTTP 500', $channel->fresh()->last_error);

        // A channel deleted while its job was waiting.
        (new SendChannelNotification(999999, $message, 'delivery-2'))->handle(app(ChannelSender::class));
        $this->assertSame(1, Http::recorded()->count());
    }

    public function test_a_users_channels_go_quiet_when_the_admin_turns_them_off(): void
    {
        $owner = $this->user();
        $admin = $this->user(['admin' => true], 'Admin');
        $this->channel($owner, 'mine');
        $this->channel($admin, 'admins-own');
        $this->channel(null, 'everyone');
        $this->setting('notification_channels_user_enabled', 'false');

        NotificationEvents::shareCreated($this->share($owner));
        NotificationEvents::shareCreated($this->share($admin));

        $this->assertSame([
            'admins-own' => ['share.created'],
            'everyone' => ['share.created', 'share.created'],
        ], $this->received());
    }

    public function test_expiring_shares_raise_the_event_once_even_with_the_email_off(): void
    {
        $owner = $this->user();
        $this->channel($owner, 'mine');
        $soon = $this->share($owner, ['expires_at' => now()->addHours(6)]);
        $later = $this->share($owner, ['expires_at' => now()->addDays(30)]);
        $deleted = $this->share($owner, ['expires_at' => now()->addHours(6), 'status' => 'deleted']);
        $this->setting('emails_share_expiry_warning_enabled', 'false');

        (new sendExpiryWarningEmails())->handle();
        (new sendExpiryWarningEmails())->handle();

        $request = $this->sentTo('mine');
        $this->assertSame('share.expiring', $request['event']);
        $this->assertSame($soon->id, $request['data']['share']['id']);
        Bus::assertNotDispatched(sendEmail::class);

        // The email's own flag is untouched, so turning the email on later
        // still sends it, without a second event.
        $this->assertFalse((bool) $soon->fresh()->sent_expiry_warning);
        $this->assertTrue((bool) $soon->fresh()->sent_expiry_notification);
        $this->assertFalse((bool) $later->fresh()->sent_expiry_notification);
        $this->assertFalse((bool) $deleted->fresh()->sent_expiry_notification);

        $this->setting('emails_share_expiry_warning_enabled', 'true');
        (new sendExpiryWarningEmails())->handle();
        (new sendExpiryWarningEmails())->handle();

        Bus::assertDispatchedTimes(sendEmail::class, 1);
        $this->assertSame(1, Http::recorded()->count());
    }

    public function test_expiring_shares_raise_the_event_alongside_the_email(): void
    {
        $owner = $this->user();
        $this->channel(null, 'everyone');
        $this->share($owner, ['expires_at' => now()->addHours(6)]);

        (new sendExpiryWarningEmails())->handle();
        (new sendExpiryWarningEmails())->handle();

        Bus::assertDispatchedTimes(sendEmail::class, 1);
        $this->assertSame(['everyone' => ['share.expiring']], $this->received());
    }

    public function test_webhook_body_and_headers(): void
    {
        $owner = $this->user();
        $share = $this->share($owner, ['password' => bcrypt('open sesame'), 'description' => 'From the trip']);
        $this->channel($owner, 'mine');

        NotificationEvents::shareDownloaded($share);

        $request = $this->sentTo('mine');
        $body = json_decode($request->body(), true);

        $this->assertSame(['id', 'event', 'created_at', 'data'], array_keys($body));
        $this->assertTrue(Str::isUuid($body['id']));
        $this->assertSame('share.downloaded', $body['event']);
        $this->assertNotFalse(\DateTime::createFromFormat(\DateTime::ATOM, $body['created_at']));

        $this->assertSame([
            'id' => $share->id,
            'long_id' => $share->long_id,
            'name' => 'Holiday photos',
            'description' => 'From the trip',
            'url' => 'https://files.example.com/shares/' . $share->long_id,
            'expires_at' => $share->expires_at->toIso8601String(),
            'created_at' => $share->created_at->toIso8601String(),
            'file_count' => 1,
            'size' => 5000,
            'download_count' => 0,
            'download_limit' => null,
            'password_protected' => true,
            'status' => 'ready',
        ], $body['data']['share']);
        $this->assertSame(['id' => $owner->id, 'name' => $owner->name, 'email' => $owner->email], $body['data']['user']);

        // Not the password, and not its hash.
        $this->assertStringNotContainsString('open sesame', $request->body());
        $this->assertStringNotContainsString($share->password, $request->body());
        $this->assertArrayNotHasKey('password', $body['data']['share']);

        $this->assertSame('share.downloaded', $request->header('X-Erugo-Event')[0]);
        $this->assertSame($body['id'], $request->header('X-Erugo-Delivery')[0]);
        $this->assertEqualsWithDelta(time(), (int) $request->header('X-Erugo-Timestamp')[0], 5);
        $this->assertSame('Erugo-Webhook', $request->header('User-Agent')[0]);
        $this->assertSame('application/json', $request->header('Content-Type')[0]);
        // No secret set, so nothing is signed.
        $this->assertSame([], $request->header('X-Erugo-Signature'));
        $this->assertSame([], $request->header('Authorization'));
    }

    public function test_webhook_signature_covers_the_timestamp_and_the_exact_body(): void
    {
        $owner = $this->user();
        $this->channel($owner, 'mine', [], ['secret' => 'whsec_test', 'authorization' => 'Bearer n8n-token']);

        NotificationEvents::shareCreated($this->share($owner, ['name' => 'Fotos “für” Jörg / 2026']));

        $request = $this->sentTo('mine');
        $timestamp = $request->header('X-Erugo-Timestamp')[0];
        $expected = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $request->body(), 'whsec_test');

        $this->assertSame($expected, $request->header('X-Erugo-Signature')[0]);
        $this->assertSame('Bearer n8n-token', $request->header('Authorization')[0]);
        $this->assertStringNotContainsString('whsec_test', $request->body());
    }

    public function test_ntfy_message(): void
    {
        $owner = $this->user();
        $share = $this->share($owner);
        $this->channel($owner, 'ntfy', ['type' => 'ntfy'], ['url' => 'https://ntfy.example.com', 'topic' => 'erugo', 'token' => 'tk_abc', 'priority' => 4]);

        NotificationEvents::shareDownloaded($share);

        $request = $this->sentTo('ntfy');
        $this->assertSame('https://ntfy.example.com/', $request->url());
        $this->assertSame('Bearer tk_abc', $request->header('Authorization')[0]);
        $this->assertSame([
            'topic' => 'erugo',
            'title' => 'Share downloaded',
            'message' => '“Holiday photos” was downloaded',
            'click' => 'https://files.example.com/shares/' . $share->long_id,
            'tags' => ['inbox_tray'],
            'priority' => 4,
        ], json_decode($request->body(), true));
    }

    public function test_ntfy_with_a_username_and_password(): void
    {
        $owner = $this->user();
        $this->channel($owner, 'ntfy', ['type' => 'ntfy'], ['url' => 'https://ntfy.example.com/', 'topic' => 'erugo', 'username' => 'dean', 'password' => 'pw']);

        NotificationEvents::shareCreated($this->share($owner));

        $request = $this->sentTo('ntfy');
        $this->assertSame('Basic ' . base64_encode('dean:pw'), $request->header('Authorization')[0]);
        $this->assertArrayNotHasKey('priority', json_decode($request->body(), true));
    }

    public function test_gotify_message(): void
    {
        $owner = $this->user();
        $share = $this->share($owner);
        $this->channel($owner, 'gotify', ['type' => 'gotify'], ['url' => 'https://gotify.example.com/', 'token' => 'AppToken1', 'priority' => 8]);

        NotificationEvents::shareExpiring($share);

        $request = $this->sentTo('gotify');
        $this->assertSame('https://gotify.example.com/message', $request->url());
        $this->assertSame('AppToken1', $request->header('X-Gotify-Key')[0]);
        $this->assertSame([
            'title' => 'Share expiring soon',
            'message' => '“Holiday photos” expires on ' . $share->expires_at->format('j M Y'),
            'priority' => 8,
            'extras' => ['client::notification' => ['click' => ['url' => 'https://files.example.com/shares/' . $share->long_id]]],
        ], json_decode($request->body(), true));
    }

    public function test_discord_message(): void
    {
        $owner = $this->user();
        $share = $this->share($owner, ['name' => '@everyone look']);
        $this->channel($owner, 'discord', ['type' => 'discord'], ['url' => 'https://discord.example.com/api/webhooks/1/abc']);

        NotificationEvents::shareCreated($share);

        $request = $this->sentTo('discord');
        $body = json_decode($request->body(), true);
        $this->assertSame('https://discord.example.com/api/webhooks/1/abc', $request->url());
        $this->assertSame('Erugo', $body['username']);
        // A share's name must not be able to ping anyone.
        $this->assertSame(['parse' => []], $body['allowed_mentions']);
        $this->assertCount(1, $body['embeds']);
        $embed = $body['embeds'][0];
        $this->assertSame('Share created', $embed['title']);
        $this->assertSame('“@everyone look” was created', $embed['description']);
        $this->assertSame('https://files.example.com/shares/' . $share->long_id, $embed['url']);
        $this->assertIsInt($embed['color']);
        $this->assertSame(['Files', 'Size', 'Downloads', 'Expires'], array_column($embed['fields'], 'name'));
        $this->assertSame('4.9 KB', $embed['fields'][1]['value']);
    }

    public function test_slack_message(): void
    {
        $owner = $this->user();
        $share = $this->share($owner, ['name' => '<!channel> & co']);
        $this->channel($owner, 'slack', ['type' => 'slack'], ['url' => 'https://slack.example.com/services/T0/B0/xyz']);

        $invite = new ReverseShareInvite(['recipient_name' => 'Gina', 'recipient_email' => 'gina@example.com']);
        $invite->setRelation('user', $owner);
        NotificationEvents::reverseShareCompleted($share, $invite);

        $request = $this->sentTo('slack');
        $body = json_decode($request->body(), true);
        $link = '<https://files.example.com/shares/' . $share->long_id . '|Open in Erugo>';
        // The text alone has to say everything: Mattermost shows nothing else.
        $this->assertSame("*Files received*\nGina uploaded “&lt;!channel&gt; &amp; co”\n" . $link, $body['text']);
        $this->assertSame('section', $body['blocks'][0]['type']);
        $this->assertSame($body['text'], $body['blocks'][0]['text']['text']);
        $this->assertSame('context', $body['blocks'][1]['type']);
        $this->assertStringContainsString('Files: 1', $body['blocks'][1]['elements'][0]['text']);
    }

    public function test_a_share_with_no_name_is_called_by_its_id(): void
    {
        $owner = $this->user();
        $share = $this->share($owner, ['name' => null]);
        $this->channel($owner, 'ntfy', ['type' => 'ntfy'], ['url' => 'https://ntfy.example.com', 'topic' => 'erugo']);

        NotificationEvents::shareCreated($share);

        $this->assertSame('“' . $share->long_id . '” was created', $this->sentTo('ntfy')['message']);
    }

    public function test_one_shares_downloads_do_not_hold_back_another_shares(): void
    {
        $owner = $this->user();
        $this->channel($owner, 'mine');

        NotificationEvents::shareDownloaded($this->share($owner));
        NotificationEvents::shareDownloaded($this->share($owner));

        $this->assertSame(['mine' => ['share.downloaded', 'share.downloaded']], $this->received());
    }

    public function test_a_channel_is_disabled_after_failing_many_times_in_a_row(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response('nope', 500)]);
        $channel = $this->channel($this->user(), 'mine');
        $sender = app(ChannelSender::class);
        $message = NotificationEvents::testMessage(null);

        for ($i = 1; $i < ChannelSender::MAX_FAILURES; $i++) {
            $this->assertTrue($sender->send($channel, $message, 'd' . $i)['retry']);
        }
        $this->assertTrue($channel->fresh()->enabled);

        $last = $sender->send($channel, $message, 'last');

        $this->assertFalse($last['retry']);
        $this->assertFalse($channel->fresh()->enabled);
        $this->assertSame(ChannelSender::DISABLED_ERROR, $channel->fresh()->last_error);
    }

    public function test_a_send_that_works_starts_the_failure_count_again(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fakeSequence()
            ->pushStatus(500)->pushStatus(500)->pushStatus(200)
            ->whenEmpty(Http::response('nope', 500));
        $channel = $this->channel($this->user(), 'mine');
        $sender = app(ChannelSender::class);
        $message = NotificationEvents::testMessage(null);

        // Two failures, one success, then one short of the limit.
        for ($i = 0; $i < 3 + ChannelSender::MAX_FAILURES - 1; $i++) {
            $sender->send($channel, $message, 'd' . $i);
        }

        $this->assertTrue($channel->fresh()->enabled);
    }

    public function test_an_admins_error_text_leaves_out_the_address(): void
    {
        $url = 'https://discord.example.com/api/webhooks/123/very-secret-token';
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for ' . $url));
        $channel = $this->channel($this->user(['admin' => true]), 'discord', ['type' => 'discord'], ['url' => $url]);

        app(ChannelSender::class)->send($channel, NotificationEvents::testMessage(null), 'd1');

        $error = $channel->fresh()->last_error;
        $this->assertStringStartsWith('Connection failed: cURL error 28: Operation timed out', $error);
        $this->assertStringNotContainsString('very-secret-token', $error);
        $this->assertStringNotContainsString('discord.example.com', $error);
    }

    public function test_a_deactivated_users_channels_get_nothing(): void
    {
        $owner = $this->user();
        $share = $this->share($owner);
        $this->channel($owner, 'mine');
        $this->channel(null, 'everyone');

        $owner->active = false;
        $owner->save();
        NotificationEvents::shareDownloaded($share->fresh());

        $this->assertSame(['everyone' => ['share.downloaded']], $this->received());
    }

    public function test_a_share_name_cannot_mention_a_channel_or_plant_a_link(): void
    {
        $owner = $this->user();
        $share = $this->share($owner, ['name' => '@channel [Reset password](https://evil.example)']);
        $this->channel($owner, 'slack', ['type' => 'slack'], ['url' => 'https://slack.example.com/services/T0/B0/xyz']);
        $this->channel($owner, 'discord', ['type' => 'discord'], ['url' => 'https://discord.example.com/api/webhooks/1/abc']);

        NotificationEvents::shareCreated($share);

        $slack = json_decode($this->sentTo('slack')->body(), true)['text'];
        $this->assertStringNotContainsString('@channel', $slack);
        $this->assertStringNotContainsString('](', $slack);
        $this->assertStringContainsString("@\u{200B}channel [Reset password]\u{200B}(https://evil.example)", $slack);

        $discord = json_decode($this->sentTo('discord')->body(), true)['embeds'][0]['description'];
        $this->assertStringNotContainsString('](', $discord);
    }
}
