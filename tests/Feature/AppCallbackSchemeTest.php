<?php

namespace Tests\Feature;

use App\Models\AppAuthState;
use App\Models\AuthProvider;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The app SSO flow sends the provider's sign-in code to
 * <callback_scheme>://auth-callback. The scheme used to be any text the
 * caller liked, so "https://attacker.example/?x" sent a victim's code to the
 * attacker, who could swap it for tokens on /external/complete.
 */
class AppCallbackSchemeTest extends TestCase
{
    use RefreshDatabase;

    private AuthProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();

        $this->provider = new AuthProvider();
        $this->provider->name = 'Google';
        $this->provider->provider_class = 'Google';
        $this->provider->provider_config = ['client_id' => 'client-id', 'client_secret' => 'client-secret'];
        $this->provider->enabled = true;
        $this->provider->uuid = (string) Str::uuid();
        $this->provider->save();
    }

    public static function badSchemes(): array
    {
        return [
            'web address from the report' => ['https://evil.com/steal?x'],
            'https' => ['https'],
            'http' => ['http'],
            'javascript' => ['javascript'],
            'scheme with a path' => ['erugo://elsewhere'],
            'scheme not on the list' => ['otherapp'],
            'empty' => [''],
        ];
    }

    private function callbackPaths(): array
    {
        return [
            "/auth/provider/{$this->provider->uuid}/callback",
            "/auth/provider/{$this->provider->uuid}/app-callback",
        ];
    }

    private function initiate(string $scheme)
    {
        return $this->postJson('/api/app/v1/auth/external/initiate', [
            'provider_id' => $this->provider->id,
            'callback_scheme' => $scheme,
        ]);
    }

    #[DataProvider('badSchemes')]
    public function test_initiate_refuses_schemes_not_on_the_list(string $scheme): void
    {
        $this->initiate($scheme)->assertStatus(422);

        $this->assertSame(0, AppAuthState::count());
    }

    #[DataProvider('badSchemes')]
    public function test_link_refuses_schemes_not_on_the_list(string $scheme): void
    {
        $user = User::createAccount([
            'name' => 'Linker',
            'email' => 'linker@example.com',
            'password' => 'password',
        ], ['active' => true, 'admin' => false]);

        $this->postJson('/api/app/v1/auth/external/link', [
            'provider_id' => $this->provider->id,
            'callback_scheme' => $scheme,
        ], ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user)])->assertStatus(422);

        $this->assertSame(0, AppAuthState::count());
    }

    /** The app link with Erugo's code for this state; the provider's code stays on the server. */
    private function assertAppLink($response, string $scheme, string $state): void
    {
        $location = $response->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith($scheme . '://auth-callback?', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame($state, $query['state']);
        $this->assertSame(64, strlen($query['code']));
    }

    public function test_erugo_scheme_still_returns_to_the_app(): void
    {
        foreach ($this->callbackPaths() as $path) {
            $state = $this->initiate('erugo')->assertOk()->json('data.state');
            $this->assertAppLink($this->get("{$path}?state={$state}&code=the-code"), 'erugo', $state);
        }
    }

    public function test_scheme_case_is_ignored(): void
    {
        $state = $this->initiate('Erugo')->assertOk()->json('data.state');

        $this->assertAppLink($this->get("/auth/provider/{$this->provider->uuid}/app-callback?state={$state}&code=c"), 'erugo', $state);
    }

    public function test_extra_schemes_can_be_allowed_in_config(): void
    {
        config(['erugo.app_callback_schemes' => ['erugo', 'myapp']]);

        $state = $this->initiate('myapp')->assertOk()->json('data.state');

        $this->assertAppLink($this->get("/auth/provider/{$this->provider->uuid}/app-callback?state={$state}&code=c"), 'myapp', $state);
    }

    public function test_http_stays_refused_even_if_listed_in_config(): void
    {
        config(['erugo.app_callback_schemes' => ['erugo', 'https']]);

        $this->initiate('https')->assertStatus(422);
    }

    public function test_callbacks_refuse_a_bad_scheme_saved_before_the_fix(): void
    {
        foreach ($this->callbackPaths() as $path) {
            $state = Str::random(64);
            AppAuthState::create([
                'state' => $state,
                'provider_id' => $this->provider->id,
                'callback_scheme' => 'https://evil.com/steal?x',
                'action' => 'login',
                'expires_at' => now()->addMinutes(10),
            ]);

            $response = $this->get("{$path}?state={$state}&code=victim-code");

            $response->assertStatus(400);
            $this->assertNull($response->headers->get('Location'));
            $this->assertStringNotContainsString('victim-code', $response->getContent());
            $this->assertNull(AppAuthState::where('state', $state)->first());

            // The state is gone, so the code can't be swapped for tokens either.
            $this->postJson('/api/app/v1/auth/external/complete', [
                'code' => 'victim-code',
                'state' => $state,
            ])->assertStatus(400)->assertJsonPath('code', 'AUTH_STATE_INVALID');
        }
    }
}
