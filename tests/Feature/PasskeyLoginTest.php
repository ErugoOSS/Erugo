<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Models\UserPasskey;
use App\Services\SettingsService;
use App\Services\Totp;
use App\Services\TwoFactor;
use App\Settings\SettingAccess;
use App\Settings\SettingVisibility;
use Cose\Algorithms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Symfony\Component\Uid\Uuid;
use Tests\TestCase;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\TrustPath\EmptyTrustPath;

/**
 * Signing in with just a passkey (passkey_login_enabled), no email or
 * password. The tests make a real P-256 key and sign with it the way a
 * phone or laptop would.
 */
class PasskeyLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
    }

    private function turnOn(bool $on = true): void
    {
        Setting::where('key', TwoFactor::SETTING_PASSKEY_LOGIN)->update(['value' => $on ? 'true' : 'false']);
        app(SettingsService::class)->clearCache();
    }

    private function setPolicy(string $policy): void
    {
        Setting::where('key', TwoFactor::SETTING_REQUIRED_FOR)->update(['value' => $policy]);
        app(SettingsService::class)->clearCache();
    }

    private function makeUser(string $email = 'user@example.com', array $flags = []): User
    {
        return User::createAccount([
            'name' => 'Test User',
            'email' => $email,
            'password' => 'password',
        ], $flags + ['active' => true]);
    }

    /** A clean guard for each request, as a real request would have. */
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

    /**
     * Save a passkey for the user and return what the "device" needs to sign
     * with it: the credential ID and the private key.
     *
     * @return array{id: string, key: \OpenSSLAsymmetricKey}
     */
    private function addPasskey(User $user): array
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $ec = openssl_pkey_get_details($key)['ec'];
        $x = str_pad($ec['x'], 32, "\0", STR_PAD_LEFT);
        $y = str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);

        // The public key in COSE form: {1: 2 (EC2), 3: -7 (ES256), -1: 1 (P-256), -2: x, -3: y}
        $cose = "\xa5\x01\x02\x03\x26\x20\x01\x21\x58\x20" . $x . "\x22\x58\x20" . $y;

        $credentialId = random_bytes(16);
        $record = CredentialRecord::create(
            $credentialId,
            'public-key',
            ['internal'],
            'none',
            EmptyTrustPath::create(),
            Uuid::fromString('00000000-0000-0000-0000-000000000000'),
            $cose,
            (string) $user->id,
            0,
        );

        $passkey = new UserPasskey(['name' => 'Laptop']);
        $passkey->user_id = $user->id;
        $passkey->credential_id = Base64UrlSafe::encodeUnpadded($credentialId);
        $passkey->credential_source = $this->serializer()->serialize($record, 'json', ['skip_null_values' => true]);
        $passkey->save();

        return ['id' => $credentialId, 'key' => $key];
    }

    private function serializer()
    {
        return (new WebauthnSerializerFactory(
            AttestationStatementSupportManager::create([NoneAttestationStatementSupport::create()])
        ))->create();
    }

    /** Ask for sign-in options: the token and the challenge to sign. */
    private function passkeyOptions(): array
    {
        $response = $this->send('/api/auth/passkey/options')->assertOk();
        $this->assertSame('required', $response->json('data.options.userVerification'));

        return $response->json('data');
    }

    /**
     * What navigator.credentials.get() would return after the user picks
     * this passkey and unlocks it.
     */
    private function sign(array $options, array $device, string $userHandle, bool $verified = true, int $counter = 1): array
    {
        $rpId = $options['options']['rpId'];
        $clientData = json_encode([
            'type' => 'webauthn.get',
            'challenge' => $options['options']['challenge'],
            'origin' => 'https://' . $rpId,
            'crossOrigin' => false,
        ]);
        // Flags: user present, plus user verified when the PIN or biometric was used.
        $flags = $verified ? "\x05" : "\x01";
        $authData = hash('sha256', $rpId, true) . $flags . pack('N', $counter);

        openssl_sign($authData . hash('sha256', $clientData, true), $signature, $device['key'], OPENSSL_ALGO_SHA256);

        $id = Base64UrlSafe::encodeUnpadded($device['id']);

        return [
            'id' => $id,
            'rawId' => $id,
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => Base64UrlSafe::encodeUnpadded($clientData),
                'authenticatorData' => Base64UrlSafe::encodeUnpadded($authData),
                'signature' => Base64UrlSafe::encodeUnpadded($signature),
                'userHandle' => Base64UrlSafe::encodeUnpadded($userHandle),
            ],
            'clientExtensionResults' => [],
        ];
    }

    private function signIn(User $user, array $device, ?string $userHandle = null, bool $verified = true)
    {
        $options = $this->passkeyOptions();

        return $this->send('/api/auth/passkey/login', [
            'token' => $options['token'],
            'credential' => $this->sign($options, $device, $userHandle ?? (string) $user->id, $verified),
        ]);
    }

    private function assertRefused($response): void
    {
        $response->assertStatus(401)
            ->assertJsonPath('code', 'PASSKEY_LOGIN_FAILED')
            ->assertJsonMissingPath('data.access_token')
            ->assertCookieMissing('refresh_token');
    }

    // ----- the setting -------------------------------------------------------

    public function test_the_setting_is_off_by_default_and_public(): void
    {
        $this->assertSame('false', Setting::where('key', 'passkey_login_enabled')->value('value'));
        $this->assertSame('system.security', Setting::where('key', 'passkey_login_enabled')->value('group'));
        $this->assertSame(SettingVisibility::Public, SettingAccess::visibility('passkey_login_enabled'));
        $this->assertFalse(app(TwoFactor::class)->passkeyLoginEnabled());
    }

    public function test_the_migration_keeps_a_choice_made_on_the_community_fork(): void
    {
        $this->turnOn();

        $migration = require database_path('migrations/2026_12_04_000002_add_passkey_login_setting.php');
        $migration->up();

        $this->assertSame('true', Setting::where('key', 'passkey_login_enabled')->value('value'));
        $this->assertSame(1, Setting::where('key', 'passkey_login_enabled')->count());
    }

    public function test_the_sign_in_page_is_told_whether_it_is_on(): void
    {
        $this->get('/')->assertSee('&quot;passkey_login_enabled&quot;:false', false);

        $this->turnOn();
        $this->get('/')->assertSee('&quot;passkey_login_enabled&quot;:true', false);
    }

    public function test_nothing_works_while_the_setting_is_off(): void
    {
        $user = $this->makeUser();
        $device = $this->addPasskey($user);

        $this->send('/api/auth/passkey/options')->assertStatus(404)->assertJsonPath('code', 'PASSKEY_LOGIN_DISABLED');

        // Options fetched while it was on stop working once it's turned off.
        $this->turnOn();
        $options = $this->passkeyOptions();
        $this->turnOn(false);

        $this->send('/api/auth/passkey/login', [
            'token' => $options['token'],
            'credential' => $this->sign($options, $device, (string) $user->id),
        ])->assertStatus(404)->assertJsonPath('code', 'PASSKEY_LOGIN_DISABLED');
    }

    // ----- signing in --------------------------------------------------------

    public function test_a_passkey_signs_in_without_a_password_or_second_step(): void
    {
        $this->turnOn();
        $user = $this->makeUser();
        $device = $this->addPasskey($user);
        // An authenticator app as well: the passkey already counts as both steps.
        $user->forceFill(['totp_secret' => Totp::generateSecret(), 'totp_enabled_at' => now()])->save();

        $response = $this->signIn($user, $device)->assertOk()->assertCookie('refresh_token');

        $this->assertNotEmpty($response->json('data.access_token'));
        $this->assertNotNull(UserPasskey::where('user_id', $user->id)->value('last_used_at'));
    }

    public function test_each_set_of_options_works_once(): void
    {
        $this->turnOn();
        $user = $this->makeUser();
        $device = $this->addPasskey($user);

        $options = $this->passkeyOptions();
        $body = [
            'token' => $options['token'],
            'credential' => $this->sign($options, $device, (string) $user->id),
        ];

        $this->send('/api/auth/passkey/login', $body)->assertOk();
        $this->assertRefused($this->send('/api/auth/passkey/login', $body));
    }

    public function test_an_unknown_passkey_is_refused(): void
    {
        $this->turnOn();
        $user = $this->makeUser();
        $device = $this->addPasskey($user);
        UserPasskey::where('user_id', $user->id)->delete();

        $this->assertRefused($this->signIn($user, $device));
    }

    public function test_a_passkey_claiming_another_account_is_refused(): void
    {
        $this->turnOn();
        $owner = $this->makeUser('owner@example.com');
        $other = $this->makeUser('other@example.com', ['admin' => true]);
        $device = $this->addPasskey($owner);

        $this->assertRefused($this->signIn($owner, $device, (string) $other->id));
    }

    public function test_a_passkey_without_a_user_handle_is_refused(): void
    {
        $this->turnOn();
        $user = $this->makeUser();
        $device = $this->addPasskey($user);

        $this->assertRefused($this->signIn($user, $device, ''));
    }

    public function test_user_verification_is_required(): void
    {
        $this->turnOn();
        $user = $this->makeUser();
        $device = $this->addPasskey($user);

        $this->assertRefused($this->signIn($user, $device, verified: false));
    }

    public function test_a_forged_signature_is_refused(): void
    {
        $this->turnOn();
        $user = $this->makeUser();
        $device = $this->addPasskey($user);
        $impostor = $this->addPasskey($user);

        // Signed with a different key than the one saved for this passkey.
        $this->assertRefused($this->signIn($user, ['id' => $device['id'], 'key' => $impostor['key']]));
    }

    public function test_a_disabled_account_cannot_sign_in(): void
    {
        $this->turnOn();
        $user = $this->makeUser();
        $device = $this->addPasskey($user);
        $user->forceFill(['active' => false, 'email_verified_at' => now()])->save();

        $this->signIn($user, $device)
            ->assertStatus(403)
            ->assertJsonPath('code', 'ACCOUNT_NOT_ACTIVE')
            ->assertCookieMissing('refresh_token');
    }

    public function test_an_unverified_email_goes_to_the_code_screen(): void
    {
        $this->turnOn();
        $user = $this->makeUser();
        $device = $this->addPasskey($user);
        $user->forceFill(['active' => false, 'email_verified_at' => null])->save();

        $this->signIn($user, $device)
            ->assertStatus(403)
            ->assertJsonPath('code', 'EMAIL_NOT_VERIFIED')
            ->assertJsonPath('data.email', 'user@example.com')
            ->assertCookieMissing('refresh_token');
    }

    public function test_guests_cannot_sign_in(): void
    {
        $this->turnOn();
        $guest = $this->makeUser('guest@example.com', ['is_guest' => true]);
        $device = $this->addPasskey($guest);

        $this->assertRefused($this->signIn($guest, $device));
    }

    // ----- the two-factor policy ---------------------------------------------

    public function test_it_meets_the_policy_and_the_session_keeps_refreshing(): void
    {
        $this->turnOn();
        $this->setPolicy(TwoFactor::POLICY_EVERYONE);
        $admin = $this->makeUser('admin@example.com', ['admin' => true]);
        $device = $this->addPasskey($admin);

        $cookie = $this->signIn($admin, $device)->assertOk()->getCookie('refresh_token', false)->getValue();

        $this->forgetAuth();
        $this->withCredentials()->withUnencryptedCookie('refresh_token', $cookie)
            ->postJson('/api/auth/refresh')
            ->assertOk();
    }

    public function test_password_sign_in_still_asks_for_the_passkey(): void
    {
        // Turning passkey sign-in on changes nothing for password sign-in:
        // the passkey is still asked for after the password.
        $this->turnOn();
        $user = $this->makeUser();
        $this->addPasskey($user);

        $this->send('/api/auth/login', ['email' => $user->email, 'password' => 'password'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'TWO_FACTOR_REQUIRED');
    }
}
