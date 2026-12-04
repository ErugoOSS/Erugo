<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AppPasskeyHandoff;
use App\Services\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\MakesPasskeys;
use Tests\TestCase;

/**
 * The mobile app answering a sign-in challenge with a passkey, through a page
 * on the server opened in a browser sheet. See AppPasskeyHandoff.
 */
class AppPasskeyHandoffTest extends TestCase
{
    use RefreshDatabase;
    use MakesPasskeys;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
    }

    private function makeUser(string $email = 'user@example.com'): User
    {
        return User::createAccount([
            'name' => 'Test User',
            'email' => $email,
            'password' => 'password',
        ], ['active' => true]);
    }

    private function forgetAuth(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();
        $this->app['tymon.jwt.auth']->unsetToken();
    }

    private function send(string $url, array $body = [])
    {
        $this->forgetAuth();

        return $this->postJson($url, $body);
    }

    /** Sign in through the app API with the password and return the challenge token. */
    private function appChallenge(User $user): string
    {
        return $this->send('/api/app/v1/auth/login', [
            'email' => $user->email,
            'password' => 'password',
            'device_name' => 'Test iPhone',
        ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'TWO_FACTOR_REQUIRED')
            ->json('data.two_factor_token');
    }

    private function initiate(string $challenge, string $scheme = 'erugo')
    {
        return $this->send('/api/app/v1/auth/two-factor/passkey/initiate', [
            'two_factor_token' => $challenge,
            'callback_scheme' => $scheme,
            'device_name' => 'Test iPhone',
        ]);
    }

    /** What the page does: get the options, sign them, send the answer. */
    private function answerOnPage(string $state, array $device, User $user)
    {
        $options = $this->send('/api/auth/two-factor/app-passkey/options', ['state' => $state])
            ->assertOk()
            ->json('data');

        return $this->send('/api/auth/two-factor/app-passkey', [
            'state' => $state,
            'credential' => $this->sign($options, $device, (string) $user->id),
        ]);
    }

    /** Pull the query out of an erugo://two-factor-callback?... link. */
    private function callbackQuery(string $url): array
    {
        $this->assertStringStartsWith('erugo://' . AppPasskeyHandoff::CALLBACK_HOST . '?', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);

        return $query;
    }

    public function test_the_app_signs_in_with_a_passkey_through_the_page(): void
    {
        $user = $this->makeUser();
        $device = $this->addPasskey($user);

        $start = $this->initiate($this->appChallenge($user))->assertOk()->json('data');
        $this->assertSame(64, strlen($start['state']));
        $this->assertSame('https://localhost/auth/app-passkey?state=' . $start['state'], $start['authorization_url']);
        $this->assertSame(TwoFactor::CHALLENGE_TTL, $start['expires_in']);

        // The page itself loads without signing in.
        $this->get('/auth/app-passkey?state=' . $start['state'])->assertOk();

        $redirect = $this->answerOnPage($start['state'], $device, $user)->assertOk()->json('data.redirect_url');
        $query = $this->callbackQuery($redirect);
        $this->assertSame($start['state'], $query['state']);
        $this->assertSame(64, strlen($query['code']));

        $this->send('/api/app/v1/auth/two-factor/passkey/complete', $query)
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.user.email', $user->email)
            ->assertJsonStructure(['data' => ['access_token', 'refresh_token', 'access_token_expires_in', 'refresh_token_expires_in']]);

        // The code works once.
        $this->send('/api/app/v1/auth/two-factor/passkey/complete', $query)
            ->assertStatus(422)
            ->assertJsonPath('code', 'TWO_FACTOR_EXPIRED');
    }

    public function test_the_code_only_works_with_its_own_state(): void
    {
        $user = $this->makeUser();
        $device = $this->addPasskey($user);
        $state = $this->initiate($this->appChallenge($user))->json('data.state');
        $query = $this->callbackQuery($this->answerOnPage($state, $device, $user)->json('data.redirect_url'));

        $this->send('/api/app/v1/auth/two-factor/passkey/complete', ['code' => $query['code'], 'state' => str_repeat('a', 64)])
            ->assertStatus(422)
            ->assertJsonPath('code', 'TWO_FACTOR_EXPIRED');

        // And a wrong guess uses the code up.
        $this->send('/api/app/v1/auth/two-factor/passkey/complete', $query)
            ->assertStatus(422)
            ->assertJsonPath('code', 'TWO_FACTOR_EXPIRED');
    }

    public function test_a_password_change_before_the_app_collects_the_code_stops_it(): void
    {
        $user = $this->makeUser();
        $device = $this->addPasskey($user);
        $state = $this->initiate($this->appChallenge($user))->json('data.state');
        $query = $this->callbackQuery($this->answerOnPage($state, $device, $user)->json('data.redirect_url'));

        $user->forceFill(['token_version' => $user->token_version + 1])->save();

        $this->send('/api/app/v1/auth/two-factor/passkey/complete', $query)
            ->assertStatus(422)
            ->assertJsonPath('code', 'TWO_FACTOR_EXPIRED');
    }

    public function test_starting_needs_a_live_challenge_and_a_passkey(): void
    {
        $this->initiate(str_repeat('x', 64))
            ->assertStatus(422)
            ->assertJsonPath('code', 'TWO_FACTOR_EXPIRED');

        // An authenticator-app user with no passkey.
        $user = $this->makeUser();
        $user->forceFill(['totp_secret' => 'JBSWY3DPEHPK3PXP', 'totp_enabled_at' => now()])->save();
        $this->initiate($this->appChallenge($user))
            ->assertStatus(422)
            ->assertJsonPath('code', 'TWO_FACTOR_EXPIRED');
    }

    public function test_only_allowed_app_schemes_are_accepted(): void
    {
        $user = $this->makeUser();
        $this->addPasskey($user);
        $challenge = $this->appChallenge($user);

        foreach (['https', 'evil', 'erugo://x'] as $scheme) {
            $this->initiate($challenge, $scheme)
                ->assertStatus(422)
                ->assertJsonPath('code', 'VALIDATION_ERROR');
        }
    }

    public function test_an_unknown_link_says_it_has_expired_without_a_way_back(): void
    {
        $this->send('/api/auth/two-factor/app-passkey/options', ['state' => str_repeat('b', 64)])
            ->assertStatus(422)
            ->assertJsonPath('code', 'TWO_FACTOR_EXPIRED')
            ->assertJsonMissingPath('data.redirect_url');
    }

    public function test_a_wrong_passkey_can_be_retried_until_the_challenge_runs_out(): void
    {
        $user = $this->makeUser();
        $this->addPasskey($user);
        $stranger = $this->addPasskey($this->makeUser('other@example.com'));
        $state = $this->initiate($this->appChallenge($user))->json('data.state');

        for ($i = 0; $i < TwoFactor::MAX_CHALLENGE_ATTEMPTS; $i++) {
            $this->answerOnPage($state, $stranger, $user)
                ->assertStatus(422)
                ->assertJsonPath('code', 'TWO_FACTOR_INVALID_PASSKEY')
                ->assertJsonMissingPath('data.redirect_url');
        }

        // The challenge is gone now, so the page sends the browser back to the app.
        $redirect = $this->send('/api/auth/two-factor/app-passkey/options', ['state' => $state])
            ->assertStatus(422)
            ->assertJsonPath('code', 'TWO_FACTOR_EXPIRED')
            ->json('data.redirect_url');
        $this->assertSame(['error' => 'TWO_FACTOR_EXPIRED', 'state' => $state], $this->callbackQuery($redirect));
    }

    public function test_a_locked_account_is_sent_back_to_the_app(): void
    {
        $user = $this->makeUser();
        $device = $this->addPasskey($user);
        $state = $this->initiate($this->appChallenge($user))->json('data.state');

        for ($i = 0; $i < TwoFactor::FAILURES_PER_15_MINUTES; $i++) {
            app(TwoFactor::class)->failChallenge('unrelated', $user);
        }

        $redirect = $this->answerOnPage($state, $device, $user)
            ->assertStatus(429)
            ->assertJsonPath('code', 'TWO_FACTOR_LOCKED')
            ->json('data.redirect_url');
        $this->assertSame(['error' => 'TWO_FACTOR_LOCKED', 'state' => $state], $this->callbackQuery($redirect));
    }
}
