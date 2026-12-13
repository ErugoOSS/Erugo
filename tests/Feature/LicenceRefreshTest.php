<?php

namespace Tests\Feature;

use App\Jobs\refreshLicence;
use App\Models\Setting;
use App\Models\User;
use App\Services\LicenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * The admin pastes a licence key; the server fetches the Pro app licence from
 * erugo.app with it and keeps it fresh. The key is a secret and stays on the
 * server. Only erugo.app saying so removes a licence.
 */
class LicenceRefreshTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'erugo_lk_AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';
    private const LICENCE = 'c2lnbmVkLWxpY2VuY2U=';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();

        config(['erugo.licence_url' => 'https://licences.test']);
        Setting::where('key', 'application_url')->update(['value' => 'https://files.acme.com']);
        Cache::flush();
    }

    private function admin(): array
    {
        $admin = User::createAccount([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'password',
        ], ['active' => true, 'admin' => true]);

        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();
        $this->app['tymon.jwt.auth']->unsetToken();

        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($admin->fresh())];
    }

    private function fakeLicence(array $overrides = []): void
    {
        Http::fake(['licences.test/*' => Http::response($overrides + [
            'licence' => self::LICENCE,
            'domain' => 'files.acme.com',
            'expires_at' => '2027-01-04T12:00:00Z',
            'paid_until' => '2027-11-01T00:00:00Z',
            'refresh_after_seconds' => 86400,
        ])]);
    }

    private function fakeError(int $status, array $body = [], array $headers = []): void
    {
        Http::fake(['licences.test/*' => Http::response($body, $status, $headers)]);
    }

    private function stored(string $key): string
    {
        return (string) Setting::where('key', $key)->value('value');
    }

    private function saveKey(array $headers): void
    {
        $this->putJson('/api/settings', ['settings' => [
            ['key' => 'licence_key', 'value' => self::KEY],
        ]], $headers)->assertOk();
    }

    public function test_saving_a_key_fetches_the_licence_straight_away(): void
    {
        $this->fakeLicence();
        $headers = $this->admin();

        $this->saveKey($headers);

        Http::assertSent(function (Request $request) {
            return $request->url() === 'https://licences.test/api/licence/refresh'
                && $request->method() === 'POST'
                && $request->hasHeader('Authorization', 'Bearer ' . self::KEY)
                && $request['instance_url'] === 'https://files.acme.com'
                && array_key_exists('version', $request->data());
        });

        $this->assertSame(self::LICENCE, $this->stored('licence'));
        $this->assertSame(self::LICENCE, $this->getJson('/api/app/v1/config')->json('data.licence'));

        $status = $this->getJson('/api/settings/licence-status', $headers)->assertOk()->json('data');
        $this->assertSame('key', $status['mode']);
        $this->assertSame('files.acme.com', $status['domain']);
        $this->assertTrue($status['domain_matches']);
        $this->assertNotNull($status['expires_at']);
        $this->assertNotNull($status['paid_until']);
        $this->assertNull($status['error']);
    }

    public function test_the_key_is_stored_encrypted_and_never_sent_out(): void
    {
        $this->fakeLicence();
        $headers = $this->admin();
        $this->saveKey($headers);

        $this->assertNotSame('', $this->stored('licence_key'));
        $this->assertStringNotContainsString('erugo_lk_', $this->stored('licence_key'));
        $this->assertNull(Setting::where('key', 'licence_key')->value('previous_value'));

        $responses = [
            $this->getJson('/api/settings/group/system.*', $headers)->assertOk(),
            $this->getJson('/api/settings/licence_key', $headers)->assertOk(),
            $this->getJson('/api/settings/licence-status', $headers)->assertOk(),
            $this->getJson('/api/app/v1/settings/licence', $headers)->assertOk(),
            $this->getJson('/api/app/v1/config'),
        ];
        foreach ($responses as $response) {
            $this->assertStringNotContainsString('erugo_lk_', $response->getContent());
        }

        $this->assertTrue($responses[3]->json('data.licence_key_set'));
        $this->assertSame(self::LICENCE, $responses[3]->json('data.licence'));
    }

    public function test_a_refusal_from_the_licence_server_removes_the_licence(): void
    {
        foreach (['invalid_key' => 401, 'revoked' => 403, 'lapsed' => 403] as $code => $http) {
            Setting::where('key', 'licence')->update(['value' => self::LICENCE]);
            Setting::where('key', 'licence_key')->update(['value' => encrypt(self::KEY, false)]);
            Http::swap(new \Illuminate\Http\Client\Factory());
            $this->fakeError($http, ['error' => $code, 'message' => 'Told to the admin.']);

            app(LicenceService::class)->refresh();

            $this->assertSame('', $this->stored('licence'), $code);
            $status = app(LicenceService::class)->status();
            $this->assertSame($code, $status['error']);
            $this->assertSame('Told to the admin.', $status['message']);
            $this->assertFalse($status['has_licence']);

        }
    }

    public function test_other_failures_keep_the_licence(): void
    {
        $failures = [
            'a firewall page' => ['unavailable', fn () => Http::fake(['licences.test/*' => Http::response('<html>Forbidden</html>', 403)])],
            'an unknown code' => ['unavailable', fn () => $this->fakeError(403, ['error' => 'something_else'])],
            'a server error' => ['unavailable', fn () => $this->fakeError(503)],
            'a rate limit' => ['rate_limited', fn () => $this->fakeError(429, ['error' => 'rate_limited'], ['Retry-After' => '120'])],
            'a redirect' => ['unavailable', fn () => $this->fakeError(302, [], ['Location' => 'https://elsewhere.test/'])],
            'an empty 200' => ['unavailable', fn () => $this->fakeError(200, ['licence' => ''])],
            'no connection' => ['unreachable', fn () => Http::fake(fn () => throw new ConnectionException('timed out'))],
        ];

        foreach ($failures as $name => [$error, $fake]) {
            Setting::where('key', 'licence')->update(['value' => self::LICENCE]);
            Setting::where('key', 'licence_key')->update(['value' => encrypt(self::KEY, false)]);
            Setting::where('key', 'licence_status')->update(['value' => '']);
            // A fresh client each time: fakes pile up and the first one wins.
            Http::swap(new \Illuminate\Http\Client\Factory());
            $fake();

            app(LicenceService::class)->refresh();

            $this->assertSame(self::LICENCE, $this->stored('licence'), $name);
            $this->assertSame($error, app(LicenceService::class)->status()['error'], $name);
        }
    }

    public function test_the_hourly_job_only_calls_out_when_a_fetch_is_due(): void
    {
        $this->fakeLicence(['refresh_after_seconds' => 7200]);
        $this->saveKey($this->admin());
        Http::assertSentCount(1);

        (new refreshLicence())->handle(app(LicenceService::class));
        Http::assertSentCount(1);

        $this->travel(3)->hours();
        (new refreshLicence())->handle(app(LicenceService::class));
        Http::assertSentCount(2);
    }

    public function test_the_job_does_nothing_without_a_key(): void
    {
        Http::fake();
        Setting::where('key', 'licence')->update(['value' => 'pasted-by-hand']);

        (new refreshLicence())->handle(app(LicenceService::class));

        Http::assertNothingSent();
        $this->assertSame('pasted-by-hand', $this->stored('licence'));
    }

    public function test_a_licence_string_can_still_be_pasted_and_replaces_the_key(): void
    {
        $this->fakeLicence();
        $headers = $this->admin();
        $this->saveKey($headers);

        $this->putJson('/api/settings', ['settings' => [
            ['key' => 'licence_key', 'value' => 'a-licence-pasted-by-hand'],
        ]], $headers)->assertOk();

        $this->assertSame('a-licence-pasted-by-hand', $this->stored('licence'));
        $this->assertSame('', $this->stored('licence_key'));
        $this->assertSame('manual', app(LicenceService::class)->status()['mode']);
    }

    public function test_an_out_of_date_settings_screen_cannot_undo_the_key(): void
    {
        $this->fakeLicence();
        $headers = $this->admin();
        $this->saveKey($headers);

        // The settings screen sends every setting it loaded back on save.
        $this->putJson('/api/settings', ['settings' => [
            ['key' => 'licence', 'value' => 'an-older-licence'],
            ['key' => 'licence_status', 'value' => '{"domain":"evil.example"}'],
            ['key' => 'licence_key', 'value' => ''],
        ]], $headers)->assertOk();

        $this->assertSame(self::LICENCE, $this->stored('licence'));
        $this->assertNotSame('', $this->stored('licence_key'));
        $this->assertSame('files.acme.com', app(LicenceService::class)->status()['domain']);
    }

    public function test_removing_the_licence_clears_everything(): void
    {
        $this->fakeLicence();
        $headers = $this->admin();
        $this->saveKey($headers);

        $this->putJson('/api/settings', ['settings' => [
            ['key' => 'licence', 'value' => self::LICENCE],
            ['key' => 'licence_key', 'value' => '', 'clear' => true],
        ]], $headers)->assertOk();

        $this->assertSame('', $this->stored('licence'));
        $this->assertSame('', $this->stored('licence_key'));
        $this->assertSame('none', app(LicenceService::class)->status()['mode']);
        $this->assertNull($this->getJson('/api/app/v1/config')->json('data.licence'));
    }

    public function test_the_app_api_takes_a_key_or_a_licence_string(): void
    {
        $this->fakeLicence(['domain' => 'other.example']);
        $headers = $this->admin();

        $data = $this->putJson('/api/app/v1/settings/licence', ['licence' => self::KEY], $headers)
            ->assertOk()->json('data');

        $this->assertSame(self::LICENCE, $data['licence']);
        $this->assertTrue($data['licence_key_set']);
        $this->assertFalse($data['licence_status']['domain_matches']);

        // Saving the screen again with the licence it was sent changes nothing.
        $this->putJson('/api/app/v1/settings/licence', ['licence' => self::LICENCE], $headers)->assertOk();
        $this->assertNotSame('', $this->stored('licence_key'));

        $data = $this->putJson('/api/app/v1/settings/licence', ['licence' => 'by-hand'], $headers)
            ->assertOk()->json('data');
        $this->assertSame('by-hand', $data['licence']);
        $this->assertFalse($data['licence_key_set']);
    }

    public function test_wildcard_domains_match_the_way_the_app_matches_them(): void
    {
        // This server is files.acme.com.
        $cases = [
            'files.acme.com' => true,
            'FILES.ACME.COM' => true,
            '*' => true,
            '*.acme.com' => true,
            '*.files.acme.com' => true,
            'acme.com' => false,
            '*.other.com' => false,
            '*.me.com' => false,
        ];

        Setting::where('key', 'licence_key')->update(['value' => encrypt(self::KEY, false)]);

        foreach ($cases as $domain => $matches) {
            Http::swap(new \Illuminate\Http\Client\Factory());
            $this->fakeLicence(['domain' => $domain]);

            app(LicenceService::class)->refresh();

            $this->assertSame($matches, app(LicenceService::class)->status()['domain_matches'], $domain);
        }
    }

    public function test_the_public_config_says_licence_keys_are_supported(): void
    {
        // erugo.app calls this without signing in before it sells a licence.
        $this->getJson('/api/app/v1/config')
            ->assertOk()
            ->assertJsonPath('data.features.licence_keys', true);
    }

    public function test_check_now_is_admin_only(): void
    {
        $user = User::createAccount([
            'name' => 'User',
            'email' => 'user@example.com',
            'password' => 'password',
        ], ['active' => true]);

        $headers = ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user->fresh())];

        $this->postJson('/api/settings/licence-refresh', [], $headers)->assertForbidden();
        $this->getJson('/api/settings/licence-status', $headers)->assertForbidden();
    }
}
