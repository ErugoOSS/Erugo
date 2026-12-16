<?php

namespace Tests\Feature;

use App\Models\AuthProvider;
use App\Models\Setting;
use App\Models\User;
use App\Services\AppPasskeyHandoff;
use App\Services\SettingsService;
use App\Services\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\MakesPasskeys;
use Tests\Concerns\CompletesAppSso;
use Tests\TestCase;

/**
 * PKCE on the app's browser sign-ins (App\Support\AppPkce): an app that
 * catches the erugo:// link with the code and state still can't finish the
 * sign-in without the verifier, which only the app that started it knows.
 */
class AppPkceTest extends TestCase
{
    use RefreshDatabase;
    use CompletesAppSso;
    use MakesPasskeys;

    // CHALLENGE is base64url(sha256(VERIFIER)) without padding.
    private const VERIFIER = 'dBjftJeZ4CVP-mJ92K9JHBkY1WNswEEsdlzA6Jh7fGg';
    private const CHALLENGE = '7clPXqhcODD2MxKZMSkIvh7hAudTjEeRiuVGYjd5NUU';
    private const OTHER_VERIFIER = 'aBjftJeZ4CVP-mJ92K9JHBkY1WNswEEsdlzA6Jh7fGg';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
        Queue::fake();
    }

    private function send(string $url, array $body = [])
    {
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();
        $this->app['tymon.jwt.auth']->unsetToken();

        return $this->postJson($url, $body);
    }

    /** A Microsoft provider that signs in user@example.com, whose account exists. */
    private function ssoSetUp(): AuthProvider
    {
        User::createAccount([
            'name' => 'Test User',
            'email' => 'user@example.com',
            'password' => 'password',
        ], ['active' => true]);

        $provider = new AuthProvider();
        $provider->name = 'Microsoft';
        $provider->provider_class = 'Microsoft';
        $provider->provider_config = ['client_id' => 'cid', 'client_secret' => 'secret', 'tenant' => '11111111-2222-3333-4444-555555555555'];
        $provider->enabled = true;
        $provider->allow_registration = false;
        $provider->uuid = (string) Str::uuid();
        $provider->trust_email = true;
        $provider->save();

        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'ms-token']),
            'graph.microsoft.com/*' => Http::response([
                'id' => 'object-id',
                'displayName' => 'Test User',
                'mail' => 'user@example.com',
            ]),
        ]);

        return $provider;
    }

    /** Starts a sign-in and goes through the provider; returns the app link's code and state. */
    private function ssoStart(AuthProvider $provider, array $pkce): array
    {
        $state = $this->send('/api/app/v1/auth/external/initiate', [
            'provider_id' => $provider->id,
            'callback_scheme' => 'erugo',
            ...$pkce,
        ])->assertOk()->json('data.state');

        return ['code' => $this->appSsoCode($provider, $state), 'state' => $state];
    }

    private function ssoComplete(array $link, array $verifier = [])
    {
        return $this->send('/api/app/v1/auth/external/complete', [...$link, ...$verifier]);
    }

    private const PKCE = ['code_challenge' => self::CHALLENGE, 'code_challenge_method' => 'S256'];

    public function test_the_app_config_says_pkce_is_taken(): void
    {
        $this->getJson('/api/app/v1/config')->assertOk()->assertJsonPath('data.features.pkce', true);
    }

    public function test_sso_with_a_challenge_finishes_with_its_verifier(): void
    {
        $link = $this->ssoStart($this->ssoSetUp(), self::PKCE);

        $this->ssoComplete($link, ['code_verifier' => self::VERIFIER])
            ->assertOk()
            ->assertJsonPath('data.user.email', 'user@example.com');
    }

    public function test_sso_without_the_verifier_stops_before_the_code_reaches_the_provider(): void
    {
        $link = $this->ssoStart($this->ssoSetUp(), self::PKCE);

        $this->ssoComplete($link)->assertStatus(400)->assertJsonPath('code', 'AUTH_PKCE_INVALID');
        Http::assertNothingSent();

        // One try: the right verifier afterwards finds the sign-in gone.
        $this->ssoComplete($link, ['code_verifier' => self::VERIFIER])
            ->assertStatus(400)
            ->assertJsonPath('code', 'AUTH_STATE_INVALID');
    }

    public function test_sso_with_another_verifier_is_refused(): void
    {
        $link = $this->ssoStart($this->ssoSetUp(), self::PKCE);

        $this->ssoComplete($link, ['code_verifier' => self::OTHER_VERIFIER])
            ->assertStatus(400)
            ->assertJsonPath('code', 'AUTH_PKCE_INVALID');
        Http::assertNothingSent();
    }

    public function test_sso_without_a_challenge_works_as_before(): void
    {
        $link = $this->ssoStart($this->ssoSetUp(), []);

        $this->ssoComplete($link)->assertOk()->assertJsonPath('data.user.email', 'user@example.com');
    }

    public function test_the_provider_code_never_reaches_the_app(): void
    {
        $link = $this->ssoStart($this->ssoSetUp(), []);

        $this->assertNotSame('provider-code', $link['code']);
        $this->assertSame(64, strlen($link['code']));
    }

    public function test_a_caught_link_does_not_work_with_another_sign_in(): void
    {
        // The catcher starts a sign-in of its own, without PKCE, and offers the
        // caught code with its own state. Its state never saw that code.
        $provider = $this->ssoSetUp();
        $caught = $this->ssoStart($provider, self::PKCE);
        $own = $this->send('/api/app/v1/auth/external/initiate', [
            'provider_id' => $provider->id,
            'callback_scheme' => 'erugo',
        ])->json('data.state');

        $this->ssoComplete(['code' => $caught['code'], 'state' => $own])
            ->assertStatus(400)
            ->assertJsonPath('code', 'AUTH_CODE_INVALID');
        Http::assertNothingSent();
    }

    public function test_a_provider_code_sent_straight_to_complete_is_refused(): void
    {
        $provider = $this->ssoSetUp();
        $state = $this->send('/api/app/v1/auth/external/initiate', [
            'provider_id' => $provider->id,
            'callback_scheme' => 'erugo',
        ])->json('data.state');

        $this->ssoComplete(['code' => 'provider-code', 'state' => $state])
            ->assertStatus(400)
            ->assertJsonPath('code', 'AUTH_CODE_INVALID');
        Http::assertNothingSent();
    }

    public function test_the_callback_works_once_per_sign_in(): void
    {
        $provider = $this->ssoSetUp();
        $link = $this->ssoStart($provider, []);

        // A second callback (a reload, a prefetch) is refused, and the link
        // the app already has still works, with the first provider code.
        $this->get("/auth/provider/{$provider->uuid}/callback?" . http_build_query(['code' => 'second', 'state' => $link['state']]))
            ->assertStatus(400);
        $this->ssoComplete($link)->assertOk()->assertJsonPath('data.user.email', 'user@example.com');
        Http::assertSent(fn ($request) => str_contains($request->url(), 'login.microsoftonline.com') && $request['code'] === 'provider-code');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'login.microsoftonline.com') && $request['code'] === 'second');
        $this->ssoComplete($link)->assertStatus(400)->assertJsonPath('code', 'AUTH_STATE_INVALID');
    }

    public function test_a_wrong_code_does_not_cancel_the_sign_in(): void
    {
        $link = $this->ssoStart($this->ssoSetUp(), []);

        $this->ssoComplete(['code' => str_repeat('x', 64), 'state' => $link['state']])
            ->assertStatus(400)
            ->assertJsonPath('code', 'AUTH_CODE_INVALID');
        $this->ssoComplete($link)->assertOk();
    }

    public function test_the_provider_code_is_stored_encrypted(): void
    {
        $link = $this->ssoStart($this->ssoSetUp(), []);

        $raw = \DB::table('app_auth_states')->where('state', $link['state'])->value('provider_code');
        $this->assertNotSame('provider-code', $raw);
        $this->assertSame('provider-code', \App\Models\AppAuthState::where('state', $link['state'])->first()->provider_code);
    }

    public function test_only_s256_challenges_are_taken(): void
    {
        $provider = $this->ssoSetUp();

        foreach ([
            ['code_challenge' => self::CHALLENGE, 'code_challenge_method' => 'plain'],
            ['code_challenge' => self::CHALLENGE],
            ['code_challenge' => 'too-short', 'code_challenge_method' => 'S256'],
            ['code_challenge_method' => 'S256'],
        ] as $pkce) {
            $this->send('/api/app/v1/auth/external/initiate', [
                'provider_id' => $provider->id,
                'callback_scheme' => 'erugo',
                ...$pkce,
            ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_ERROR');
        }
    }

    public function test_linking_a_provider_keeps_the_challenge(): void
    {
        $provider = $this->ssoSetUp();
        $user = User::where('email', 'user@example.com')->first();
        $token = $this->send('/api/app/v1/auth/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertOk()->json('data.access_token');

        $state = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/app/v1/auth/external/link', [
                'provider_id' => $provider->id,
                'callback_scheme' => 'erugo',
                ...self::PKCE,
            ])->assertOk()->json('data.state');
        $link = ['code' => $this->appSsoCode($provider, $state), 'state' => $state];

        $this->ssoComplete($link)->assertStatus(400)->assertJsonPath('code', 'AUTH_PKCE_INVALID');
        Http::assertNothingSent();
    }

    private function passkeySignIn(array $pkce): array
    {
        Setting::where('key', TwoFactor::SETTING_PASSKEY_LOGIN)->update(['value' => 'true']);
        app(SettingsService::class)->clearCache();
        $user = User::createAccount([
            'name' => 'Test User',
            'email' => 'user@example.com',
            'password' => 'password',
        ], ['active' => true]);
        $device = $this->addPasskey($user);

        $state = $this->send('/api/app/v1/auth/passkey/initiate', [
            'callback_scheme' => 'erugo',
            ...$pkce,
        ])->assertOk()->json('data.state');

        $options = $this->send('/api/auth/two-factor/app-passkey/options', ['state' => $state])
            ->assertOk()
            ->json('data');
        $redirect = $this->send('/api/auth/two-factor/app-passkey', [
            'state' => $state,
            'credential' => $this->sign($options, $device, (string) $user->id),
        ])->assertOk()->json('data.redirect_url');

        $this->assertStringStartsWith('erugo://' . AppPasskeyHandoff::SIGN_IN_CALLBACK_HOST . '?', $redirect);
        parse_str(parse_url($redirect, PHP_URL_QUERY), $query);

        return $query;
    }

    public function test_a_passkey_sign_in_with_a_challenge_needs_its_verifier(): void
    {
        $query = $this->passkeySignIn(self::PKCE);

        // Caught link alone: refused, and the code is used up.
        $this->send('/api/app/v1/auth/passkey/complete', $query)
            ->assertStatus(422)
            ->assertJsonPath('code', 'PASSKEY_LOGIN_EXPIRED');
        $this->send('/api/app/v1/auth/passkey/complete', [...$query, 'code_verifier' => self::VERIFIER])
            ->assertStatus(422);
    }

    public function test_a_passkey_sign_in_with_a_challenge_finishes_with_its_verifier(): void
    {
        $query = $this->passkeySignIn(self::PKCE);

        $this->send('/api/app/v1/auth/passkey/complete', [...$query, 'code_verifier' => self::VERIFIER])
            ->assertOk()
            ->assertJsonPath('data.user.email', 'user@example.com');
    }
}
