<?php

namespace Tests\Feature;

use App\Models\NotificationChannel;
use App\Models\Setting;
use App\Models\User;
use App\Services\Notifications\AddressGuard;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The API for notification channels: who can see and change which channels,
 * that secrets never come back out, the two admin settings, and where a
 * channel is allowed to send to.
 */
class NotificationChannelsApiTest extends TestCase
{
    use RefreshDatabase;

    private const SIGNING_SECRET = 'signing-secret-do-not-leak';
    private const TOKEN = 'tk_token_do_not_leak';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();

        // No real DNS in tests: these names are public, anything else unknown.
        AddressGuard::$resolver = fn (string $host) => match ($host) {
            'hooks.example.com', 'ntfy.example.com', 'other.example.com' => ['93.184.216.34'],
            'internal.example.com' => ['10.0.0.5'],
            'mixed.example.com' => ['93.184.216.34', '127.0.0.1'],
            default => [],
        };
    }

    protected function tearDown(): void
    {
        AddressGuard::$resolver = null;
        parent::tearDown();
    }

    private function user(array $flags = []): User
    {
        return User::createAccount([
            'name' => 'User',
            'email' => 'user' . Str::random(6) . '@example.com',
            'password' => 'password',
        ], $flags + ['active' => true]);
    }

    private function admin(): User
    {
        return $this->user(['admin' => true]);
    }

    private function setting(string $key, string $value): void
    {
        Setting::where('key', $key)->update(['value' => $value]);
        // The settings list is also remembered in memory for the length of a
        // request, and a test is one long request.
        app(SettingsService::class)->clearCache();
    }

    private function webhook(array $overrides = []): array
    {
        return array_replace_recursive([
            'name' => 'My webhook',
            'type' => 'webhook',
            'events' => ['share.created', 'share.downloaded'],
            'config' => ['url' => 'https://hooks.example.com/erugo', 'secret' => self::SIGNING_SECRET],
        ], $overrides);
    }

    private function ntfy(array $config = []): array
    {
        return [
            'name' => 'Phone',
            'type' => 'ntfy',
            'events' => ['share.downloaded'],
            'config' => $config + ['url' => 'https://ntfy.example.com', 'topic' => 'erugo', 'token' => self::TOKEN],
        ];
    }

    public function test_a_user_can_create_list_update_and_delete_a_channel(): void
    {
        $user = $this->user();

        $created = $this->actingAs($user, 'api')->postJson('/api/notification-channels', $this->webhook())
            ->assertCreated()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.channel.scope', 'user')
            ->assertJsonPath('data.channel.config.url', 'https://hooks.example.com/erugo')
            ->assertJsonPath('data.channel.enabled', true);
        $id = $created->json('data.channel.id');

        $list = $this->getJson('/api/notification-channels')->assertOk();
        $this->assertCount(1, $list->json('data.channels'));
        $this->assertSame(['share.created', 'share.downloaded', 'reverse_share.completed', 'share.expiring'], $list->json('data.events'));
        $this->assertSame(['webhook', 'ntfy', 'gotify', 'discord', 'slack'], array_column($list->json('data.types'), 'type'));
        $this->assertTrue($list->json('data.can_manage'));

        $this->putJson("/api/notification-channels/{$id}", [
            'name' => 'Renamed',
            'events' => ['share.expiring'],
            'enabled' => false,
        ])->assertOk()
            ->assertJsonPath('data.channel.name', 'Renamed')
            ->assertJsonPath('data.channel.events', ['share.expiring'])
            ->assertJsonPath('data.channel.enabled', false);

        $this->deleteJson("/api/notification-channels/{$id}")->assertOk();
        $this->assertSame(0, NotificationChannel::count());
    }

    public function test_config_is_encrypted_in_the_database(): void
    {
        $this->actingAs($this->user(), 'api')->postJson('/api/notification-channels', $this->webhook())->assertCreated();

        $raw = DB::table('notification_channels')->value('config');
        $this->assertStringNotContainsString(self::SIGNING_SECRET, $raw);
        $this->assertStringNotContainsString('hooks.example.com', $raw);
        $this->assertSame(self::SIGNING_SECRET, NotificationChannel::first()->config['secret']);
    }

    public function test_secrets_are_never_sent_back(): void
    {
        $user = $this->user();

        $created = $this->actingAs($user, 'api')->postJson('/api/notification-channels', $this->webhook())->assertCreated();
        $this->assertStringNotContainsString(self::SIGNING_SECRET, $created->getContent());
        $this->assertTrue($created->json('data.channel.secrets.secret'));
        $this->assertFalse($created->json('data.channel.secrets.authorization'));
        $this->assertArrayNotHasKey('secret', $created->json('data.channel.config'));

        $list = $this->getJson('/api/notification-channels')->assertOk();
        $this->assertStringNotContainsString(self::SIGNING_SECRET, $list->getContent());

        $updated = $this->putJson('/api/notification-channels/' . $created->json('data.channel.id'), ['name' => 'Again'])->assertOk();
        $this->assertStringNotContainsString(self::SIGNING_SECRET, $updated->getContent());
    }

    public function test_a_discord_or_slack_address_is_a_secret_too(): void
    {
        $url = 'https://hooks.example.com/services/T000/B000/do-not-leak';

        foreach (['discord', 'slack'] as $type) {
            $response = $this->actingAs($this->user(), 'api')->postJson('/api/notification-channels', [
                'name' => $type,
                'type' => $type,
                'events' => ['share.created'],
                'config' => ['url' => $url],
            ])->assertCreated();

            $this->assertStringNotContainsString('do-not-leak', $response->getContent());
            $this->assertTrue($response->json('data.channel.secrets.url'));
        }
    }

    public function test_an_update_that_leaves_a_secret_out_keeps_it(): void
    {
        $user = $this->user();
        $id = $this->actingAs($user, 'api')->postJson('/api/notification-channels', $this->webhook())->json('data.channel.id');

        // Left out altogether, and sent blank the way the form does.
        $this->putJson("/api/notification-channels/{$id}", ['config' => ['url' => 'https://hooks.example.com/erugo']])->assertOk();
        $this->assertSame(self::SIGNING_SECRET, NotificationChannel::find($id)->config['secret']);

        $this->putJson("/api/notification-channels/{$id}", ['config' => ['url' => 'https://hooks.example.com/erugo', 'secret' => '']])
            ->assertOk()
            ->assertJsonPath('data.channel.secrets.secret', true);
        $this->assertSame(self::SIGNING_SECRET, NotificationChannel::find($id)->config['secret']);

        $this->putJson("/api/notification-channels/{$id}", ['config' => ['secret' => 'a-new-secret']])->assertOk();
        $this->assertSame('a-new-secret', NotificationChannel::find($id)->config['secret']);
        $this->assertSame('https://hooks.example.com/erugo', NotificationChannel::find($id)->config['url']);
    }

    public function test_a_secret_can_be_cleared_when_asked(): void
    {
        $user = $this->user();
        $id = $this->actingAs($user, 'api')->postJson('/api/notification-channels', $this->webhook())->json('data.channel.id');

        $this->putJson("/api/notification-channels/{$id}", ['clear_secrets' => ['secret']])
            ->assertOk()
            ->assertJsonPath('data.channel.secrets.secret', false);
        $this->assertArrayNotHasKey('secret', NotificationChannel::find($id)->config);

        // A secret the channel can't work without can't be cleared.
        $ntfy = $this->postJson('/api/notification-channels', [
            'name' => 'Gotify', 'type' => 'gotify', 'events' => ['share.created'],
            'config' => ['url' => 'https://hooks.example.com', 'token' => self::TOKEN],
        ])->json('data.channel.id');
        $this->putJson("/api/notification-channels/{$ntfy}", ['clear_secrets' => ['token']])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['config.token'], 'data.errors');
    }

    public function test_changing_the_address_needs_the_token_again(): void
    {
        $user = $this->user();
        $id = $this->actingAs($user, 'api')->postJson('/api/notification-channels', $this->ntfy())->json('data.channel.id');

        // Otherwise the stored token would be sent to the new address.
        $this->putJson("/api/notification-channels/{$id}", ['config' => ['url' => 'https://other.example.com', 'topic' => 'erugo']])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['config.token'], 'data.errors');
        $this->assertSame('https://ntfy.example.com', NotificationChannel::find($id)->config['url']);

        $this->putJson("/api/notification-channels/{$id}", ['config' => ['url' => 'https://other.example.com', 'topic' => 'erugo', 'token' => 'new-token']])
            ->assertOk();
        $this->assertSame('https://other.example.com', NotificationChannel::find($id)->config['url']);

        // Anything else can change without it.
        $this->putJson("/api/notification-channels/{$id}", ['config' => ['topic' => 'other-topic']])->assertOk();
        $this->assertSame('new-token', NotificationChannel::find($id)->config['token']);
    }

    public function test_ntfy_can_switch_from_a_token_to_a_username_and_password(): void
    {
        $user = $this->user();
        $id = $this->actingAs($user, 'api')->postJson('/api/notification-channels', $this->ntfy())->json('data.channel.id');

        // The form is told which fields belong to which way of signing in.
        $ntfy = collect($this->getJson('/api/notification-channels')->json('data.types'))->firstWhere('type', 'ntfy');
        $auth = array_column($ntfy['fields'], 'auth', 'name');
        $this->assertSame(['url' => null, 'topic' => null, 'token' => 'token', 'username' => 'password', 'password' => 'password', 'priority' => null], $auth);
        // And which settings the form keeps folded away, and which numbers have names.
        $this->assertSame(['token', 'username', 'password', 'priority'], array_column(array_filter($ntfy['fields'], fn ($f) => $f['advanced']), 'name'));
        $this->assertSame(['priority'], array_column(array_filter($ntfy['fields'], fn ($f) => $f['named']), 'name'));

        // What the form sends when the choice changes: the old token is
        // cleared, so it isn't left behind and used in place of the password.
        $this->putJson("/api/notification-channels/{$id}", [
            'config' => ['url' => 'https://ntfy.example.com', 'topic' => 'erugo', 'username' => 'dean', 'password' => 'pw'],
            'clear_secrets' => ['token'],
        ])->assertOk()
            ->assertJsonPath('data.channel.secrets.token', false)
            ->assertJsonPath('data.channel.secrets.password', true)
            ->assertJsonPath('data.channel.config.username', 'dean');
        $this->assertSame(['url', 'topic', 'username', 'password'], array_keys(NotificationChannel::find($id)->config));

        // And back to no sign-in at all.
        $this->putJson("/api/notification-channels/{$id}", [
            'config' => ['url' => 'https://ntfy.example.com', 'topic' => 'erugo', 'username' => ''],
            'clear_secrets' => ['token', 'password'],
        ])->assertOk();
        $this->assertSame(['url', 'topic'], array_keys(NotificationChannel::find($id)->config));
    }

    public function test_a_user_cannot_read_or_change_someone_elses_channel(): void
    {
        $owner = $this->user();
        $id = $this->actingAs($owner, 'api')->postJson('/api/notification-channels', $this->webhook())->json('data.channel.id');

        $this->actingAs($this->user(), 'api');
        $this->assertSame([], $this->getJson('/api/notification-channels')->json('data.channels'));
        $this->putJson("/api/notification-channels/{$id}", ['name' => 'Mine now'])->assertNotFound();
        $this->postJson("/api/notification-channels/{$id}/test")->assertNotFound();
        $this->deleteJson("/api/notification-channels/{$id}")->assertNotFound();

        // Not even an admin, through the personal routes or the server-wide ones.
        $this->actingAs($this->admin(), 'api');
        $this->putJson("/api/notification-channels/{$id}", ['name' => 'Mine now'])->assertNotFound();
        $this->putJson("/api/notification-channels/instance/{$id}", ['name' => 'Mine now'])->assertNotFound();
        $this->deleteJson("/api/notification-channels/instance/{$id}")->assertNotFound();

        $this->assertSame('My webhook', NotificationChannel::find($id)->name);
        $this->assertSame($owner->id, NotificationChannel::find($id)->user_id);
    }

    public function test_only_admins_can_touch_server_wide_channels(): void
    {
        $id = $this->actingAs($this->admin(), 'api')
            ->postJson('/api/notification-channels/instance', $this->webhook(['name' => 'Everyone']))
            ->assertCreated()
            ->assertJsonPath('data.channel.scope', 'instance')
            ->json('data.channel.id');
        $this->assertNull(NotificationChannel::find($id)->user_id);

        // It isn't one of the admin's personal channels.
        $this->assertSame([], $this->getJson('/api/notification-channels')->json('data.channels'));
        $this->assertCount(1, $this->getJson('/api/notification-channels/instance')->json('data.channels'));

        $this->actingAs($this->user(), 'api');
        $this->getJson('/api/notification-channels/instance')->assertForbidden();
        $this->postJson('/api/notification-channels/instance', $this->webhook())->assertForbidden();
        $this->putJson("/api/notification-channels/instance/{$id}", ['name' => 'Hacked'])->assertForbidden();
        $this->postJson("/api/notification-channels/instance/{$id}/test")->assertForbidden();
        $this->deleteJson("/api/notification-channels/instance/{$id}")->assertForbidden();
        // Nor through the personal routes.
        $this->putJson("/api/notification-channels/{$id}", ['name' => 'Hacked'])->assertNotFound();
        $this->deleteJson("/api/notification-channels/{$id}")->assertNotFound();

        $this->assertSame('Everyone', NotificationChannel::find($id)->name);
    }

    public function test_a_request_cannot_choose_the_owner(): void
    {
        $other = $this->user();
        $user = $this->user();

        $this->actingAs($user, 'api')
            ->postJson('/api/notification-channels', $this->webhook() + ['user_id' => $other->id])
            ->assertCreated();

        $this->assertSame($user->id, NotificationChannel::first()->user_id);
    }

    public function test_signed_out_requests_are_refused(): void
    {
        $this->getJson('/api/notification-channels')->assertUnauthorized();
        $this->postJson('/api/notification-channels', $this->webhook())->assertUnauthorized();
        $this->getJson('/api/notification-channels/instance')->assertUnauthorized();
    }

    public function test_guests_and_restricted_users_cannot_have_channels(): void
    {
        foreach ([['is_guest' => true], ['is_restricted' => true]] as $flags) {
            $this->actingAs($this->user($flags), 'api');
            $this->getJson('/api/notification-channels')->assertForbidden();
            $this->postJson('/api/notification-channels', $this->webhook())->assertForbidden();
        }
        $this->assertSame(0, NotificationChannel::count());
    }

    public function test_admin_can_turn_channels_off_for_users(): void
    {
        $user = $this->user();
        $id = $this->actingAs($user, 'api')->postJson('/api/notification-channels', $this->webhook())->json('data.channel.id');

        $this->setting('notification_channels_user_enabled', 'false');

        $this->postJson('/api/notification-channels', $this->webhook())
            ->assertForbidden()
            ->assertJsonPath('code', 'NOTIFICATION_CHANNELS_DISABLED');
        $this->putJson("/api/notification-channels/{$id}", ['name' => 'x'])->assertForbidden();
        $this->postJson("/api/notification-channels/{$id}/test")->assertForbidden();

        // What they had is still listed, and they can still remove it.
        $list = $this->getJson('/api/notification-channels')->assertOk();
        $this->assertFalse($list->json('data.can_manage'));
        $this->assertCount(1, $list->json('data.channels'));
        $this->deleteJson("/api/notification-channels/{$id}")->assertOk();

        // Admins aren't affected.
        $this->actingAs($this->admin(), 'api')->postJson('/api/notification-channels', $this->webhook())->assertCreated();
    }

    public function test_the_two_settings_are_seeded_with_safe_defaults(): void
    {
        $this->assertSame('true', Setting::where('key', 'notification_channels_user_enabled')->value('value'));
        $this->assertSame('false', Setting::where('key', 'notification_channels_allow_private')->value('value'));

        // A user can read the first (the page needs it) but not the second.
        $this->actingAs($this->user(), 'api');
        $this->getJson('/api/settings/notification_channels_user_enabled')->assertOk();
        $this->getJson('/api/settings/notification_channels_allow_private')->assertStatus(403);
    }

    public function test_type_events_and_config_are_validated(): void
    {
        $this->actingAs($this->user(), 'api');

        $this->postJson('/api/notification-channels', $this->webhook(['type' => 'pager']))
            ->assertStatus(422)->assertJsonValidationErrors(['type'], 'data.errors');
        $this->postJson('/api/notification-channels', ['events' => ['share.deleted']] + $this->webhook())
            ->assertStatus(422)->assertJsonValidationErrors(['events.0'], 'data.errors');
        $this->postJson('/api/notification-channels', ['events' => []] + $this->webhook())
            ->assertStatus(422)->assertJsonValidationErrors(['events'], 'data.errors');
        $this->postJson('/api/notification-channels', ['name' => ''] + $this->webhook())
            ->assertStatus(422)->assertJsonValidationErrors(['name'], 'data.errors');
        $this->postJson('/api/notification-channels', ['config' => []] + $this->webhook())
            ->assertStatus(422);

        // Each type has its own required settings.
        $this->postJson('/api/notification-channels', $this->ntfy(['topic' => '']))
            ->assertStatus(422)->assertJsonValidationErrors(['config.topic'], 'data.errors');
        $this->postJson('/api/notification-channels', $this->ntfy(['topic' => 'has spaces/and slashes']))
            ->assertStatus(422)->assertJsonValidationErrors(['config.topic'], 'data.errors');
        $this->postJson('/api/notification-channels', $this->ntfy(['priority' => 9]))
            ->assertStatus(422)->assertJsonValidationErrors(['config.priority'], 'data.errors');
        $this->postJson('/api/notification-channels', [
            'name' => 'Gotify', 'type' => 'gotify', 'events' => ['share.created'],
            'config' => ['url' => 'https://hooks.example.com'],
        ])->assertStatus(422)->assertJsonValidationErrors(['config.token'], 'data.errors');
        $this->postJson('/api/notification-channels', [
            'name' => 'Discord', 'type' => 'discord', 'events' => ['share.created'], 'config' => ['url' => ''],
        ])->assertStatus(422)->assertJsonValidationErrors(['config.url'], 'data.errors');

        $this->assertSame(0, NotificationChannel::count());

        // Settings that belong to another type are dropped, not stored.
        $this->postJson('/api/notification-channels', $this->webhook(['config' => ['topic' => 'nope', 'extra' => 'x']]))->assertCreated();
        $this->assertSame(['url', 'secret'], array_keys(NotificationChannel::first()->config));
    }

    public function test_only_http_and_https_addresses_are_accepted(): void
    {
        $this->actingAs($this->admin(), 'api');

        $bad = [
            'ftp://hooks.example.com/x',
            'file:///etc/passwd',
            'gopher://hooks.example.com/',
            'javascript:alert(1)',
            'hooks.example.com/no-scheme',
            'https://user:pass@hooks.example.com/',
            'https://hooks.example.com\\@127.0.0.1/',
            'https://hooks.example.com /x',
            'http://2130706433/',
            'http://0x7f.0.0.1/',
            'http://127.1/',
        ];
        foreach ($bad as $url) {
            $this->postJson('/api/notification-channels', $this->webhook(['config' => ['url' => $url]]))
                ->assertStatus(422)
                ->assertJsonValidationErrors(['config.url'], 'data.errors');
        }
        $this->assertSame(0, NotificationChannel::count());
    }

    public function test_a_user_cannot_point_a_channel_at_a_private_address(): void
    {
        $this->actingAs($this->user(), 'api');

        $private = [
            'http://127.0.0.1/hook',
            'http://localhost/hook',
            'http://10.1.2.3/hook',
            'http://172.16.0.1/hook',
            'http://192.168.1.10:8080/hook',
            'http://169.254.169.254/latest/meta-data/',
            'http://100.64.0.1/',
            'http://0.0.0.0/',
            'http://[::1]/hook',
            'http://[fc00::1]/hook',
            'http://[fd12:3456::1]/hook',
            'http://[fe80::1]/hook',
            'http://[::ffff:127.0.0.1]/hook',
            'http://[::ffff:10.0.0.1]/hook',
            'http://[64:ff9b::7f00:1]/hook',
            // Other ways of writing an IPv4 address inside an IPv6 one.
            'http://[64:ff9b:1::7f00:1]/hook',
            'http://[::ffff:0:7f00:1]/hook',
            // Not in the range public IPv6 addresses come from.
            'http://[4000::1]/hook',
            'http://[3fff::1]/hook',
            'https://internal.example.com/hook',
            // One private address among public ones is enough.
            'https://mixed.example.com/hook',
            // A name that doesn't resolve can't be checked, so it's refused.
            'https://nowhere.example.com/hook',
        ];
        foreach ($private as $url) {
            $response = $this->postJson('/api/notification-channels', $this->webhook(['config' => ['url' => $url]]));
            $this->assertSame(422, $response->status(), $url . ' was accepted');
            $response->assertJsonValidationErrors(['config.url'], 'data.errors');
        }
        $this->assertSame(0, NotificationChannel::count());

        $this->postJson('/api/notification-channels', $this->webhook(['config' => ['url' => 'http://93.184.216.34/hook']]))->assertCreated();
        $this->postJson('/api/notification-channels', $this->webhook(['config' => ['url' => 'https://[2606:2800:220:1:248:1893:25c8:1946]/hook']]))->assertCreated();
        $this->assertFalse($this->getJson('/api/notification-channels')->json('data.private_addresses_allowed'));
    }

    public function test_admins_and_server_wide_channels_can_use_private_addresses(): void
    {
        $this->actingAs($this->admin(), 'api');

        // The usual homelab setup: ntfy on the same network, by name or by IP.
        $this->postJson('/api/notification-channels', $this->webhook(['config' => ['url' => 'http://192.168.1.10:8080/hook']]))->assertCreated();
        $this->postJson('/api/notification-channels', $this->ntfy(['url' => 'http://ntfy:80']))->assertCreated();
        $this->postJson('/api/notification-channels/instance', $this->webhook(['config' => ['url' => 'http://localhost:5678/webhook/abc']]))->assertCreated();
    }

    public function test_admin_can_let_users_use_private_addresses(): void
    {
        $this->setting('notification_channels_allow_private', 'true');

        $this->actingAs($this->user(), 'api')
            ->postJson('/api/notification-channels', $this->webhook(['config' => ['url' => 'http://192.168.1.10/hook']]))
            ->assertCreated();
        $this->assertTrue($this->getJson('/api/notification-channels')->json('data.private_addresses_allowed'));
    }

    public function test_the_address_is_checked_again_when_sending(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        $user = $this->user();

        // Saved while private addresses were allowed, sent after they weren't.
        $this->setting('notification_channels_allow_private', 'true');
        $id = $this->actingAs($user, 'api')
            ->postJson('/api/notification-channels', $this->webhook(['config' => ['url' => 'http://192.168.1.10/hook']]))
            ->json('data.channel.id');
        $this->setting('notification_channels_allow_private', 'false');

        $this->postJson("/api/notification-channels/{$id}/test")
            ->assertStatus(422)
            ->assertJsonPath('data.channel.last_status', 'failed')
            ->assertJsonPath('data.channel.last_error', 'Blocked address');

        // And a name that was public when saved but now resolves to the LAN.
        $other = $this->postJson('/api/notification-channels', $this->webhook())->json('data.channel.id');
        AddressGuard::$resolver = fn () => ['192.168.1.10'];
        $this->postJson("/api/notification-channels/{$other}/test")
            ->assertStatus(422)
            ->assertJsonPath('data.channel.last_error', 'Blocked address');

        Http::assertNothingSent();
    }

    public function test_a_checked_host_is_tied_to_the_addresses_that_were_checked(): void
    {
        // This is what stops a second DNS answer sending the request elsewhere.
        $check = AddressGuard::check('https://hooks.example.com:8443/x', false);

        $this->assertTrue($check['ok']);
        $this->assertSame([CURLOPT_RESOLVE => ['hooks.example.com:8443:93.184.216.34']], $check['curl']);
    }

    public function test_sending_a_test_records_the_result(): void
    {
        Http::fake(['hooks.example.com/*' => Http::response('', 204)]);
        $user = $this->user();
        $id = $this->actingAs($user, 'api')->postJson('/api/notification-channels', $this->webhook())->json('data.channel.id');

        $this->postJson("/api/notification-channels/{$id}/test")
            ->assertOk()
            ->assertJsonPath('data.channel.last_status', 'ok')
            ->assertJsonPath('data.channel.last_error', null);
        $this->assertNotNull(NotificationChannel::find($id)->last_sent_at);

        Http::assertSent(fn ($request) => $request->url() === 'https://hooks.example.com/erugo'
            && $request->header('X-Erugo-Event')[0] === 'test'
            && $request['event'] === 'test'
            && $request['data']['user']['email'] === $user->email);
    }

    public function test_a_user_only_sees_the_status_of_a_failed_send(): void
    {
        Http::fake(['*' => Http::response('internal detail: db password is hunter2', 500)]);

        $id = $this->actingAs($this->user(), 'api')->postJson('/api/notification-channels', $this->webhook())->json('data.channel.id');
        $response = $this->postJson("/api/notification-channels/{$id}/test")
            ->assertStatus(422)
            ->assertJsonPath('data.channel.last_error', 'HTTP 500');
        $this->assertStringNotContainsString('hunter2', $response->getContent());

        // An admin gets the start of the answer, which is what you need to fix it.
        $adminId = $this->actingAs($this->admin(), 'api')->postJson('/api/notification-channels', $this->webhook())->json('data.channel.id');
        $this->postJson("/api/notification-channels/{$adminId}/test")
            ->assertStatus(422)
            ->assertJsonPath('data.channel.last_error', 'HTTP 500: internal detail: db password is hunter2');
    }

    public function test_a_redirect_is_not_followed(): void
    {
        Http::fake(['*' => Http::response('', 302, ['Location' => 'http://127.0.0.1/admin'])]);

        $id = $this->actingAs($this->user(), 'api')->postJson('/api/notification-channels', $this->webhook())->json('data.channel.id');
        $this->postJson("/api/notification-channels/{$id}/test")
            ->assertStatus(422)
            ->assertJsonPath('data.channel.last_error', 'HTTP 302');

        Http::assertSentCount(1);
    }

    public function test_channels_per_user_are_capped(): void
    {
        $user = $this->user();
        for ($i = 0; $i < NotificationChannel::MAX_PER_OWNER; $i++) {
            $channel = new NotificationChannel(['name' => "c{$i}", 'type' => 'webhook', 'config' => ['url' => 'https://hooks.example.com/'], 'events' => ['share.created']]);
            $channel->user_id = $user->id;
            $channel->save();
        }

        $this->actingAs($user, 'api')->postJson('/api/notification-channels', $this->webhook())
            ->assertStatus(422)
            ->assertJsonPath('code', 'CHANNEL_LIMIT_REACHED');

        // The cap is per owner.
        $this->actingAs($this->user(), 'api')->postJson('/api/notification-channels', $this->webhook())->assertCreated();
    }

    public function test_the_test_button_is_rate_limited(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        $id = $this->actingAs($this->user(), 'api')->postJson('/api/notification-channels', $this->webhook())->json('data.channel.id');

        for ($i = 0; $i < 10; $i++) {
            $this->postJson("/api/notification-channels/{$id}/test")->assertOk();
        }
        $this->postJson("/api/notification-channels/{$id}/test")->assertStatus(429);
    }

    public function test_a_draft_can_be_tested_before_it_is_saved(): void
    {
        Http::fake(['hooks.example.com/*' => Http::response('', 204)]);
        $user = $this->user();

        $this->actingAs($user, 'api')
            ->postJson('/api/notification-channels/test-draft', $this->webhook(['config' => ['authorization' => 'Bearer draft']]))
            ->assertOk();

        Http::assertSent(fn ($request) => $request->url() === 'https://hooks.example.com/erugo'
            && $request['event'] === 'test'
            && $request->header('Authorization')[0] === 'Bearer draft'
            && $request->hasHeader('X-Erugo-Signature'));
        // Nothing was stored.
        $this->assertSame(0, NotificationChannel::count());
    }

    public function test_a_draft_test_is_checked_like_a_save(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        $this->actingAs($this->user(), 'api');

        $this->postJson('/api/notification-channels/test-draft', ['config' => ['url' => 'https://hooks.example.com/x']])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['type'], 'data.errors');
        $this->postJson('/api/notification-channels/test-draft', ['type' => 'ntfy', 'config' => ['url' => 'https://ntfy.example.com']])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['config.topic'], 'data.errors');
        $this->postJson('/api/notification-channels/test-draft', $this->webhook(['config' => ['url' => 'ftp://hooks.example.com/x']]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['config.url'], 'data.errors');
        $this->postJson('/api/notification-channels/test-draft', $this->webhook(['events' => ['share.exploded']]))
            ->assertStatus(422);

        Http::assertNothingSent();
    }

    public function test_a_users_draft_cannot_be_tested_against_a_private_address(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        $this->actingAs($this->user(), 'api');

        foreach (['http://127.0.0.1/hook', 'http://192.168.1.10/hook', 'https://internal.example.com/hook', 'https://mixed.example.com/hook'] as $url) {
            $this->postJson('/api/notification-channels/test-draft', $this->webhook(['config' => ['url' => $url]]))
                ->assertStatus(422)
                ->assertJsonValidationErrors(['config.url'], 'data.errors');
        }
        Http::assertNothingSent();

        // An admin's own draft, and a server-wide one, may go there.
        $this->actingAs($this->admin(), 'api');
        $this->postJson('/api/notification-channels/test-draft', $this->webhook(['config' => ['url' => 'http://192.168.1.10/hook']]))->assertOk();
        $this->postJson('/api/notification-channels/instance/test-draft', $this->webhook(['config' => ['url' => 'http://192.168.1.10/hook']]))->assertOk();
    }

    public function test_a_draft_test_of_a_saved_channel_uses_its_saved_secrets(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        $user = $this->user();
        $id = $this->actingAs($user, 'api')->postJson('/api/notification-channels', $this->ntfy())->json('data.channel.id');

        // Same address, token left blank: the saved token goes out.
        $this->postJson('/api/notification-channels/test-draft', [
            'channel_id' => $id,
            'config' => ['url' => 'https://ntfy.example.com', 'topic' => 'another'],
        ])->assertOk();
        Http::assertSent(fn ($request) => $request->header('Authorization')[0] === 'Bearer ' . self::TOKEN
            && $request['topic'] === 'another');

        // The test changed nothing on the channel itself.
        $channel = NotificationChannel::find($id);
        $this->assertSame('erugo', $channel->config['topic']);
        $this->assertNull($channel->last_status);

        // A Slack channel's only setting is its address, which is a secret,
        // so the form has nothing to send but the channel's id.
        $slack = $this->postJson('/api/notification-channels', [
            'name' => 'Team', 'type' => 'slack', 'events' => ['share.created'],
            'config' => ['url' => 'https://hooks.example.com/slack'],
        ])->json('data.channel.id');
        $this->postJson('/api/notification-channels/test-draft', ['channel_id' => $slack, 'config' => []])->assertOk();
        Http::assertSent(fn ($request) => $request->url() === 'https://hooks.example.com/slack');
    }

    public function test_a_draft_test_cannot_send_a_saved_secret_to_a_new_address(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        $user = $this->user();
        $id = $this->actingAs($user, 'api')->postJson('/api/notification-channels', $this->ntfy())->json('data.channel.id');

        $this->postJson('/api/notification-channels/test-draft', [
            'channel_id' => $id,
            'config' => ['url' => 'https://other.example.com', 'topic' => 'erugo'],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['config.token'], 'data.errors');
        Http::assertNothingSent();

        // Typing the token in again is fine, and so is dropping it.
        $this->postJson('/api/notification-channels/test-draft', [
            'channel_id' => $id,
            'config' => ['url' => 'https://other.example.com', 'topic' => 'erugo', 'token' => 'tk_new'],
        ])->assertOk();
        $this->postJson('/api/notification-channels/test-draft', [
            'channel_id' => $id,
            'config' => ['url' => 'https://other.example.com', 'topic' => 'erugo'],
            'clear_secrets' => ['token'],
        ])->assertOk();
        Http::assertSent(fn ($request) => !$request->hasHeader('Authorization'));
    }

    public function test_a_draft_test_follows_the_same_permissions_as_saving(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        $owner = $this->user();
        $id = $this->actingAs($owner, 'api')->postJson('/api/notification-channels', $this->ntfy())->json('data.channel.id');

        // Someone else can't borrow the owner's saved token.
        $this->actingAs($this->user(), 'api')
            ->postJson('/api/notification-channels/test-draft', ['channel_id' => $id, 'config' => ['url' => 'https://ntfy.example.com', 'topic' => 'erugo']])
            ->assertStatus(404);
        // Nor can an admin reach it through the server-wide route.
        $this->actingAs($this->admin(), 'api')
            ->postJson('/api/notification-channels/instance/test-draft', ['channel_id' => $id, 'config' => ['url' => 'https://ntfy.example.com', 'topic' => 'erugo']])
            ->assertStatus(404);

        // Server-wide drafts are for admins only.
        $this->actingAs($owner, 'api')
            ->postJson('/api/notification-channels/instance/test-draft', $this->webhook())
            ->assertStatus(403);

        // And with channels turned off for users, no drafts either.
        $this->setting('notification_channels_user_enabled', 'false');
        $this->postJson('/api/notification-channels/test-draft', $this->webhook())->assertStatus(403);

        Http::assertNothingSent();
    }

    public function test_a_failed_draft_test_says_why(): void
    {
        Http::fake(['*' => Http::response('internal detail', 500)]);

        $response = $this->actingAs($this->user(), 'api')
            ->postJson('/api/notification-channels/test-draft', $this->webhook())
            ->assertStatus(422)
            ->assertJsonPath('code', 'TEST_FAILED')
            ->assertJsonPath('data.error', 'HTTP 500');
        $this->assertStringNotContainsString('internal detail', $response->getContent());
    }

    public function test_draft_tests_share_the_test_buttons_rate_limit(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        $id = $this->actingAs($this->user(), 'api')->postJson('/api/notification-channels', $this->webhook())->json('data.channel.id');

        for ($i = 0; $i < 5; $i++) {
            $this->postJson("/api/notification-channels/{$id}/test")->assertOk();
            $this->postJson('/api/notification-channels/test-draft', $this->webhook())->assertOk();
        }
        $this->postJson('/api/notification-channels/test-draft', $this->webhook())->assertStatus(429);
    }

    public function test_deleting_a_user_deletes_their_channels(): void
    {
        $user = $this->user();
        $this->actingAs($user, 'api')->postJson('/api/notification-channels', $this->webhook())->assertCreated();
        $admin = $this->admin();
        $this->actingAs($admin, 'api')->postJson('/api/notification-channels/instance', $this->webhook())->assertCreated();

        $this->deleteJson("/api/users/{$user->id}")->assertOk();

        $this->assertSame(0, NotificationChannel::where('user_id', $user->id)->count());
        $this->assertSame(1, NotificationChannel::whereNull('user_id')->count());
    }

    public function test_a_draft_test_with_a_list_of_channel_ids_is_refused(): void
    {
        $user = $this->user();
        $this->actingAs($user, 'api')->postJson('/api/notification-channels', $this->webhook())->assertCreated();

        $this->actingAs($user, 'api')
            ->postJson('/api/notification-channels/test-draft', ['channel_id' => [1, 2], 'config' => []])
            ->assertStatus(404);
    }

    public function test_nat64_to_a_public_address_is_still_public(): void
    {
        $this->assertTrue(AddressGuard::isPublic('64:ff9b::5db8:d822'));
        $this->assertFalse(AddressGuard::isPublic('64:ff9b::a00:1'));
        $this->assertTrue(AddressGuard::isPublic('2a00:1450:4009:81f::200e'));
    }
}
