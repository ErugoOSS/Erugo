<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Services\Altcha;
use App\Services\Captcha;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

class CaptchaTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    private function set(array $settings): void
    {
        foreach ($settings as $key => $value) {
            Setting::where('key', $key)->update(['value' => $value]);
        }
        app(SettingsService::class)->clearCache();
    }

    private function useAltcha(): void
    {
        $this->set(['captcha_provider' => 'altcha', 'altcha_max_number' => '1000']);
    }

    private function useExternal(string $provider): void
    {
        $this->set([
            'captcha_provider' => $provider,
            "{$provider}_site_key" => 'site-key',
            "{$provider}_secret_key" => 'secret-key',
        ]);
    }

    private function makeUser(bool $admin = false): User
    {
        $user = User::factory()->create();
        $user->forceFill(['admin' => $admin, 'active' => true, 'is_guest' => false])->save();

        return $user;
    }

    private function login(User $user, ?string $captcha = null, string $url = '/api/auth/login')
    {
        return $this->postJson($url, ['email' => $user->email, 'password' => 'password', 'captcha' => $captcha]);
    }

    /** Solve a challenge the way the widget does and return the payload. */
    private function solve(array $challenge, array $changes = []): string
    {
        for ($number = 0; $number <= $challenge['maxnumber']; $number++) {
            if (hash('sha256', $challenge['salt'] . $number) === $challenge['challenge']) {
                return base64_encode(json_encode($changes + [
                    'algorithm' => $challenge['algorithm'],
                    'challenge' => $challenge['challenge'],
                    'number' => $number,
                    'salt' => $challenge['salt'],
                    'signature' => $challenge['signature'],
                ]));
            }
        }

        $this->fail('Challenge could not be solved');
    }

    public function test_off_by_default(): void
    {
        $this->assertFalse(app(Captcha::class)->isEnabled());
        $this->getJson('/api/captcha/challenge')->assertNotFound();
        $this->login($this->makeUser())->assertOk();
    }

    public function test_altcha_solution_is_required_and_works_once(): void
    {
        $user = $this->makeUser();
        $this->useAltcha();

        $this->login($user)->assertStatus(422)->assertJson(['code' => 'CAPTCHA_FAILED']);

        $payload = $this->solve($this->getJson('/api/captcha/challenge')->assertOk()->json());
        $this->login($user, $payload)->assertOk();
        $this->login($user, $payload)->assertStatus(422);
    }

    public function test_altcha_rejects_forged_and_expired_solutions(): void
    {
        $this->useAltcha();
        $altcha = app(Altcha::class);
        $challenge = $altcha->createChallenge();

        $this->assertFalse($altcha->verify($this->solve($challenge, ['signature' => str_repeat('0', 64)])));
        $this->assertFalse($altcha->verify($this->solve($challenge, ['number' => -1])));
        $this->assertFalse($altcha->verify($this->solve($challenge, ['algorithm' => 'SHA-1'])));
        $this->assertFalse($altcha->verify($this->solve($challenge, [
            'salt' => preg_replace('/expires=\d+/', 'expires=9999999999', $challenge['salt']),
        ])));
        $this->assertFalse($altcha->verify('not base64 json'));
        $this->assertFalse($altcha->verify($this->solve($altcha->createChallenge(time() - Altcha::TTL - 5))));
        $this->assertTrue($altcha->verify($this->solve($challenge)));
    }

    public function test_altcha_digits_cannot_move_from_the_number_into_the_expiry(): void
    {
        $this->useAltcha();
        $altcha = app(Altcha::class);

        do {
            $challenge = $altcha->createChallenge();
            $payload = json_decode(base64_decode($this->solve($challenge)), true);
            $digits = (string) $payload['number'];
        } while (strlen($digits) < 2 || $digits[1] === '0');

        $shifted = $this->solve($challenge, [
            'salt' => $challenge['salt'] . $digits[0],
            'number' => (int) substr($digits, 1),
        ]);

        $this->assertFalse($altcha->verify($shifted));
    }

    public function test_requests_without_an_answer_do_not_use_up_someones_attempts(): void
    {
        $user = $this->makeUser();
        $this->useAltcha();

        for ($i = 0; $i < 15; $i++) {
            $this->login($user)->assertStatus(422);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.20']);
        $this->login($user, $this->solve(app(Altcha::class)->createChallenge()))->assertOk();
    }

    public function test_wrong_answers_are_limited_per_address(): void
    {
        $user = $this->makeUser();
        $this->useAltcha();

        for ($i = 0; $i < 30; $i++) {
            $this->login($user)->assertStatus(422);
        }

        $this->login($user)->assertStatus(429);
    }

    public function test_refused_app_calls_do_not_use_up_someones_attempts(): void
    {
        $user = $this->makeUser();
        $this->useAltcha();
        $this->set(['captcha_block_app' => 'true']);

        for ($i = 0; $i < 15; $i++) {
            $this->login($user, null, '/api/app/v1/auth/login')->assertForbidden();
        }

        $this->login($user, $this->solve(app(Altcha::class)->createChallenge()))->assertOk();
    }

    public function test_the_other_forms_are_protected(): void
    {
        $this->useAltcha();

        foreach (['forgot-password', 'register', 'resend-verification'] as $route) {
            $this->postJson("/api/auth/{$route}", ['email' => 'someone@example.com'])
                ->assertStatus(422)->assertJson(['code' => 'CAPTCHA_FAILED']);
        }
    }

    public static function externalProviders(): array
    {
        return [
            'turnstile' => ['turnstile', 'https://challenges.cloudflare.com/turnstile/v0/siteverify'],
            'recaptcha' => ['recaptcha', 'https://www.google.com/recaptcha/api/siteverify'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('externalProviders')]
    public function test_external_provider_decides(string $provider, string $url): void
    {
        $user = $this->makeUser();
        $this->useExternal($provider);
        Http::fake([$url => Http::sequence()
            ->push(['success' => true])
            ->push(['success' => false])
            ->push('nope', 500)]);

        $this->login($user, 'token')->assertOk();
        Http::assertSent(fn ($request) => $request->url() === $url
            && $request['secret'] === 'secret-key' && $request['response'] === 'token');

        $this->login($user, 'token')->assertStatus(422);
        $this->login($user, 'token')->assertStatus(422);
    }

    public function test_unreachable_provider_fails_closed_and_no_token_asks_nobody(): void
    {
        $user = $this->makeUser();
        $this->useExternal('turnstile');
        Http::fake(fn () => throw new ConnectionException('down'));

        $this->login($user, 'token')->assertStatus(422);

        Http::fake();
        $this->login($user)->assertStatus(422);
        $this->login($user, str_repeat('a', 5000))->assertStatus(422);
    }

    public function test_the_app_api_is_left_alone_unless_the_admin_refuses_it(): void
    {
        $user = $this->makeUser();
        $this->useAltcha();

        $this->login($user, null, '/api/app/v1/auth/login')->assertOk();

        $this->set(['captcha_block_app' => 'true']);
        $this->login($user, null, '/api/app/v1/auth/login')
            ->assertForbidden()->assertJson(['code' => 'CAPTCHA_APP_BLOCKED']);

        foreach (['forgot-password', 'register', 'resend-verification'] as $route) {
            $this->postJson("/api/app/v1/auth/{$route}", [])->assertForbidden();
        }

        // Nothing to get around once the captcha is off.
        $this->set(['captcha_provider' => 'none']);
        $this->login($user, null, '/api/app/v1/auth/login')->assertOk();
    }

    public function test_an_external_provider_cannot_be_saved_without_its_keys(): void
    {
        $admin = $this->makeUser(admin: true);
        $headers = ['Authorization' => 'Bearer ' . JWTAuth::fromUser($admin)];
        $save = fn (array $settings) => $this->putJson('/api/settings', ['settings' => $settings], $headers);

        $save([['key' => 'captcha_provider', 'value' => 'turnstile']])->assertStatus(422);
        $save([['key' => 'captcha_provider', 'value' => 'hcaptcha']])->assertStatus(422);

        $save([
            ['key' => 'captcha_provider', 'value' => 'turnstile'],
            ['key' => 'turnstile_site_key', 'value' => 'site'],
            ['key' => 'turnstile_secret_key', 'value' => 'secret'],
        ])->assertOk();

        $save([['key' => 'turnstile_secret_key', 'value' => '', 'clear' => true]])->assertStatus(422);
        $save([['key' => 'turnstile_site_key', 'value' => '']])->assertStatus(422);

        // The secret is never sent back, and an empty one keeps what is saved.
        $save([['key' => 'turnstile_secret_key', 'value' => '']])->assertOk();
        $this->getJson('/api/settings/turnstile_secret_key', $headers)
            ->assertJsonPath('data.setting.value', '')
            ->assertJsonPath('data.setting.is_set', true);
    }

    public function test_disable_captcha_command(): void
    {
        $this->useExternal('recaptcha');

        $this->artisan('disable-captcha')->assertSuccessful();

        $this->assertFalse(app(Captcha::class)->isEnabled());
    }

    public function test_altcha_enabled_in_erugo_security_carries_over(): void
    {
        Setting::forceCreate(['key' => 'altcha_enabled', 'value' => 'true', 'group' => 'system.security']);
        $migration = require database_path('migrations/2026_12_08_000001_add_captcha_settings.php');

        $migration->up();

        $this->assertSame('altcha', Setting::where('key', 'captcha_provider')->value('value'));
    }
}
