<?php

namespace Tests\Feature;

use App\Jobs\ComputeFileChecksums;
use App\Jobs\sendEmail;
use App\Models\ReverseShareInvite;
use App\Models\Setting;
use App\Models\Share;
use App\Models\UploadSession;
use App\Models\User;
use App\Support\ApiTokens;
use App\Support\ExpiresIn;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File as Fs;
use Illuminate\Support\Facades\Queue;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * Personal API tokens: making and revoking them, where they work and where
 * they don't, and the /api/v1 endpoints scripts use with them.
 */
class ApiTokensTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'correct-horse-1';
    private const HOOK_KEY = 'test-hook-key';

    private const ALL = [
        ApiTokens::SHARES_READ,
        ApiTokens::SHARES_CREATE,
        ApiTokens::SHARES_MANAGE,
        ApiTokens::REVERSE_SHARES_CREATE,
    ];

    private array $cleanup = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
        Queue::fake();
        config(['services.tusd.hook_secret' => self::HOOK_KEY]);
    }

    protected function tearDown(): void
    {
        foreach (Share::all() as $share) {
            $this->cleanup[] = storage_path('app/shares/' . $share->path);
        }
        foreach (UploadSession::all() as $session) {
            $this->cleanup[] = storage_path('app/uploads/' . $session->upload_id);
        }
        foreach ($this->cleanup as $path) {
            is_dir($path) ? Fs::deleteDirectory($path) : @unlink($path);
        }
        parent::tearDown();
    }

    // ----- helpers -----

    private function user(array $flags = []): User
    {
        return User::createAccount([
            'name' => 'Token User',
            'email' => 'u' . uniqid() . '@example.com',
            'password' => self::PASSWORD,
        ], $flags + ['active' => true, 'admin' => false]);
    }

    private function setting(string $key, ?string $value): void
    {
        Setting::where('key', $key)->update(['value' => $value]);
        // Settings are also remembered in memory for the length of a request,
        // which in a test is the whole test.
        app(\App\Services\SettingsService::class)->clearCache();
        Cache::flush();
    }

    /**
     * In production each request starts clean. In a test the guards and
     * jwt-auth remember the last user and token, so clear them.
     */
    private function fresh(): static
    {
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();
        $this->app['tymon.jwt.auth']->unsetToken();

        return $this;
    }

    private function jwt(User $user): array
    {
        $this->fresh();

        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user->fresh()), 'Accept' => 'application/json'];
    }

    private function token(User $user, array $abilities = self::ALL, ?Carbon $expiresAt = null): string
    {
        return ApiTokens::plainText($user->createToken('test token', $abilities, $expiresAt));
    }

    private function bearer(string $token): array
    {
        $this->fresh();

        return ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'];
    }

    private function upload(string $token, array $fields = [])
    {
        if (!isset($fields['file']) && !isset($fields['files']) && !isset($fields['upload_ids'])) {
            $fields['file'] = UploadedFile::fake()->createWithContent('build.txt', 'the build output');
        }

        return $this->post('/api/v1/shares', $fields, $this->bearer($token));
    }

    private function hook(string $type, array $upload, ?string $bearer = null)
    {
        $headers = $bearer ? ['Authorization' => ['Bearer ' . $bearer]] : [];

        return $this->postJson('/api/tusd-hooks', [
            'Type' => $type,
            'Event' => [
                'Upload' => $upload,
                'HTTPRequest' => ['Header' => $headers],
            ],
        ], ['Hook-Secret' => self::HOOK_KEY]);
    }

    /**
     * Run one file through the tusd hooks the way tusd would, and return
     * its upload ID.
     */
    private function tusUpload(string $bearer, string $filename = 'big.bin', string $content = 'sent through tusd'): string
    {
        $uploadId = bin2hex(random_bytes(16));
        $upload = ['ID' => $uploadId, 'Size' => strlen($content), 'MetaData' => ['filename' => $filename, 'filetype' => 'text/plain']];

        $this->hook('pre-create', ['Size' => strlen($content), 'MetaData' => $upload['MetaData']], $bearer)->assertOk();
        $this->hook('post-create', $upload, $bearer)->assertOk();

        @mkdir(storage_path('app/uploads'), 0755, true);
        file_put_contents(storage_path('app/uploads/' . $uploadId), $content);
        $this->cleanup[] = storage_path('app/uploads/' . $uploadId);

        $this->hook('post-finish', $upload)->assertOk();

        return $uploadId;
    }

    // ----- making, listing and revoking tokens -----

    public function test_a_user_can_create_list_and_revoke_tokens(): void
    {
        $user = $this->user();

        $created = $this->postJson('/api/users/me/api-tokens', [
            'name' => 'CI',
            'abilities' => [ApiTokens::SHARES_CREATE, ApiTokens::SHARES_READ],
            'expires_in_days' => 30,
            'password' => self::PASSWORD,
        ], $this->jwt($user))->assertStatus(201);

        $plain = $created->json('data.plain_text_token');
        $this->assertStringStartsWith('erugo_', $plain);
        $created->assertJsonPath('data.token.name', 'CI')
            ->assertJsonPath('data.token.abilities', [ApiTokens::SHARES_CREATE, ApiTokens::SHARES_READ]);
        $this->assertEqualsWithDelta(
            now()->addDays(30)->timestamp,
            Carbon::parse($created->json('data.token.expires_at'))->timestamp,
            60
        );

        // Only a hash is stored.
        $this->assertStringNotContainsString($plain, json_encode(DB::table('personal_access_tokens')->get()));

        // The list never has the token in it.
        $list = $this->getJson('/api/users/me/api-tokens', $this->jwt($user))->assertOk();
        $list->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.password_required', true)
            ->assertJsonCount(1, 'data.tokens')
            ->assertJsonPath('data.tokens.0.name', 'CI')
            ->assertJsonPath('data.tokens.0.last_used_at', null);
        $this->assertStringNotContainsString($plain, $list->getContent());
        $this->assertStringNotContainsString('plain_text_token', $list->getContent());

        // It works, and using it shows in the list.
        $this->getJson('/api/v1/me', $this->bearer($plain))->assertOk()->assertJsonPath('data.token.name', 'CI');
        $this->assertNotNull($this->getJson('/api/users/me/api-tokens', $this->jwt($user))->json('data.tokens.0.last_used_at'));

        $id = $list->json('data.tokens.0.id');
        $this->deleteJson('/api/users/me/api-tokens/' . $id, [], $this->jwt($user))
            ->assertOk()
            ->assertJsonCount(0, 'data.tokens');

        $this->getJson('/api/v1/me', $this->bearer($plain))->assertStatus(401);
    }

    public function test_creating_a_token_needs_the_current_password(): void
    {
        $user = $this->user();
        $payload = ['name' => 'CI', 'abilities' => [ApiTokens::SHARES_READ]];

        $this->postJson('/api/users/me/api-tokens', $payload, $this->jwt($user))
            ->assertStatus(422)->assertJsonPath('code', 'INVALID_PASSWORD');
        $this->postJson('/api/users/me/api-tokens', $payload + ['password' => 'wrong'], $this->jwt($user))
            ->assertStatus(422)->assertJsonPath('code', 'INVALID_PASSWORD');

        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_someone_who_only_signs_in_with_sso_can_create_a_token_without_a_password(): void
    {
        $user = $this->user(['password_set' => false]);

        $this->getJson('/api/users/me/api-tokens', $this->jwt($user))->assertJsonPath('data.password_required', false);
        $this->postJson('/api/users/me/api-tokens', ['name' => 'CI', 'abilities' => [ApiTokens::SHARES_READ]], $this->jwt($user))
            ->assertStatus(201);
    }

    public function test_token_names_scopes_and_expiry_are_validated(): void
    {
        $user = $this->user();
        $base = ['password' => self::PASSWORD];

        $this->postJson('/api/users/me/api-tokens', $base + ['abilities' => [ApiTokens::SHARES_READ]], $this->jwt($user))->assertStatus(422);
        $this->postJson('/api/users/me/api-tokens', $base + ['name' => 'x', 'abilities' => []], $this->jwt($user))->assertStatus(422);
        $this->postJson('/api/users/me/api-tokens', $base + ['name' => 'x', 'abilities' => ['*']], $this->jwt($user))->assertStatus(422);
        $this->postJson('/api/users/me/api-tokens', $base + ['name' => 'x', 'abilities' => ['admin']], $this->jwt($user))->assertStatus(422);
        $this->postJson('/api/users/me/api-tokens', $base + ['name' => 'x', 'abilities' => [ApiTokens::SHARES_READ], 'expires_in_days' => 0], $this->jwt($user))->assertStatus(422);

        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_a_user_cannot_have_more_than_the_maximum_number_of_tokens(): void
    {
        $user = $this->user();
        for ($i = 0; $i < ApiTokens::MAX_PER_USER; $i++) {
            $user->createToken('t' . $i, [ApiTokens::SHARES_READ]);
        }

        $this->postJson('/api/users/me/api-tokens', [
            'name' => 'one too many',
            'abilities' => [ApiTokens::SHARES_READ],
            'password' => self::PASSWORD,
        ], $this->jwt($user))->assertStatus(422)->assertJsonPath('code', 'TOO_MANY_API_TOKENS');
    }

    public function test_a_guest_cannot_create_or_list_tokens(): void
    {
        $guest = $this->user(['is_guest' => true]);

        $this->getJson('/api/users/me/api-tokens', $this->jwt($guest))->assertStatus(403);
        $this->postJson('/api/users/me/api-tokens', [
            'name' => 'x',
            'abilities' => [ApiTokens::SHARES_CREATE],
            'password' => self::PASSWORD,
        ], $this->jwt($guest))->assertStatus(403)->assertJsonPath('code', 'API_TOKENS_NOT_AVAILABLE');
    }

    public function test_one_user_cannot_revoke_another_users_token(): void
    {
        $owner = $this->user();
        $other = $this->user();
        $plain = $this->token($owner);
        $id = $owner->tokens()->value('id');

        $this->deleteJson('/api/users/me/api-tokens/' . $id, [], $this->jwt($other))->assertStatus(404);
        $this->getJson('/api/v1/me', $this->bearer($plain))->assertOk();
    }

    // ----- where a token works and where it doesn't -----

    public function test_a_token_is_refused_on_every_session_route(): void
    {
        $admin = $this->user(['admin' => true]);
        $plain = $this->token($admin);
        $share = $this->shareFor($admin);

        $routes = [
            ['GET', '/api/users/me'],
            ['PUT', '/api/users/me'],
            ['GET', '/api/users/me/two-factor'],
            ['GET', '/api/users/me/api-tokens'],
            ['POST', '/api/users/me/api-tokens'],
            ['DELETE', '/api/users/me/api-tokens/' . $admin->tokens()->value('id')],
            ['GET', '/api/users'],
            ['DELETE', '/api/users/' . $admin->id . '/api-tokens'],
            ['GET', '/api/settings/group/system.*'],
            ['PUT', '/api/settings'],
            ['GET', '/api/shares'],
            ['GET', '/api/shares/all'],
            ['POST', '/api/shares/' . $share->id . '/expire'],
            ['POST', '/api/uploads/create-share-from-uploads'],
            ['POST', '/api/reverse-shares/invite'],
            ['GET', '/api/stats'],
            ['GET', '/api/app/v1/users/me'],
            ['GET', '/api/app/v1/shares'],
        ];

        foreach ($routes as [$method, $uri]) {
            $status = $this->json($method, $uri, ['name' => 'x', 'abilities' => self::ALL, 'password' => self::PASSWORD], $this->bearer($plain))->getStatusCode();
            $this->assertSame(401, $status, "$method $uri answered $status to an API token");
        }

        // The old /api/user route handed over the whole user record.
        $this->getJson('/api/user', $this->bearer($plain))->assertStatus(404);

        $this->assertSame(1, $admin->tokens()->count());
        $this->assertFalse($share->fresh()->expired);
    }

    public function test_a_session_token_is_refused_on_the_v1_api(): void
    {
        $user = $this->user();

        $this->getJson('/api/v1/me', $this->jwt($user))->assertStatus(401)->assertJsonPath('code', 'INVALID_TOKEN');
        $this->getJson('/api/v1/shares', $this->jwt($user))->assertStatus(401);
        $this->fresh()->getJson('/api/v1/me')->assertStatus(401);
        $this->getJson('/api/v1/me', $this->bearer('erugo_notarealtoken'))->assertStatus(401);
    }

    public function test_wrong_tokens_from_one_address_are_throttled(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->getJson('/api/v1/me', $this->bearer('erugo_wrong' . $i))->assertStatus(401);
        }

        $this->getJson('/api/v1/me', $this->bearer('erugo_wrong'))->assertStatus(429)->assertHeader('Retry-After');
    }

    public function test_one_token_is_limited_to_so_many_requests_a_minute(): void
    {
        $plain = $this->token($this->user());

        for ($i = 0; $i < 120; $i++) {
            $this->getJson('/api/v1/me', $this->bearer($plain))->assertOk();
        }

        $this->getJson('/api/v1/me', $this->bearer($plain))->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS');
    }

    public function test_me_describes_the_user_the_token_and_the_limits(): void
    {
        $user = $this->user();
        $this->setting('max_share_size', '2');
        $this->setting('max_share_size_unit', 'GB');
        $this->setting('application_url', 'https://files.example.com');

        $response = $this->getJson('/api/v1/me', $this->bearer($this->token($user, [ApiTokens::SHARES_READ])))->assertOk();

        $response->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.user.email', $user->email)
            ->assertJsonPath('data.token.name', 'test token')
            ->assertJsonPath('data.token.abilities', [ApiTokens::SHARES_READ])
            ->assertJsonPath('data.token.expires_at', null)
            ->assertJsonPath('data.limits.max_share_size', 2 * 1024 * 1024 * 1024)
            ->assertJsonPath('data.limits.max_expiry_days', 10)
            ->assertJsonPath('data.limits.default_expiry_days', 7)
            ->assertJsonPath('data.uploads.tus_endpoint', 'https://files.example.com/files/');

        // Nothing else about the user leaks out.
        $this->assertSame(['id', 'name', 'email'], array_keys($response->json('data.user')));
    }

    public function test_each_scope_is_enforced(): void
    {
        $user = $this->user();
        $share = $this->shareFor($user);
        $this->setting('allow_reverse_shares', 'true');

        $needs = [
            ApiTokens::SHARES_READ => [['GET', '/api/v1/shares'], ['GET', '/api/v1/shares/' . $share->id]],
            ApiTokens::SHARES_CREATE => [['POST', '/api/v1/shares']],
            ApiTokens::SHARES_MANAGE => [
                ['POST', '/api/v1/shares/' . $share->id . '/expire'],
                ['POST', '/api/v1/shares/' . $share->id . '/extend'],
                ['POST', '/api/v1/shares/' . $share->id . '/download-limit'],
                ['DELETE', '/api/v1/shares/' . $share->id],
            ],
            ApiTokens::REVERSE_SHARES_CREATE => [['POST', '/api/v1/reverse-shares/invites']],
        ];

        foreach ($needs as $scope => $routes) {
            // A token with every scope but the one the route needs.
            $without = $this->token($user, array_values(array_diff(self::ALL, [$scope])));
            foreach ($routes as [$method, $uri]) {
                $this->json($method, $uri, [], $this->bearer($without))
                    ->assertStatus(403)
                    ->assertJsonPath('code', 'MISSING_SCOPE')
                    ->assertJsonPath('data.required_scope', $scope);
            }
        }

        // And each scope on its own opens its routes. An empty request is
        // enough to get past the scope check; 422 is the route's own answer.
        foreach ($needs as $scope => $routes) {
            $only = $this->token($user, [$scope]);
            foreach ($routes as [$method, $uri]) {
                $status = $this->json($method, $uri, [], $this->bearer($only))->getStatusCode();
                $this->assertContains($status, [200, 422], "$method $uri answered $status with only $scope");
            }
        }

        // /me needs no scope at all.
        $this->getJson('/api/v1/me', $this->bearer($this->token($user, [ApiTokens::SHARES_CREATE])))->assertOk();
    }

    public function test_expired_and_revoked_tokens_fail(): void
    {
        $user = $this->user();

        $expired = $this->token($user, self::ALL, now()->subMinute());
        $this->getJson('/api/v1/me', $this->bearer($expired))->assertStatus(401)->assertJsonPath('code', 'INVALID_TOKEN');

        $soon = $this->token($user, self::ALL, now()->addHour());
        $this->getJson('/api/v1/me', $this->bearer($soon))->assertOk();
        $this->travel(2)->hours();
        $this->getJson('/api/v1/me', $this->bearer($soon))->assertStatus(401);
        $this->travelBack();

        $revoked = $this->token($user);
        $user->tokens()->delete();
        $this->getJson('/api/v1/me', $this->bearer($revoked))->assertStatus(401);
    }

    public function test_turning_api_tokens_off_stops_them_working(): void
    {
        $user = $this->user();
        $plain = $this->token($user);

        $this->assertSame('true', Setting::where('key', ApiTokens::SETTING_ENABLED)->value('value'));
        $this->assertSame('system.security', Setting::where('key', ApiTokens::SETTING_ENABLED)->value('group'));

        // An admin turns it off the way every setting is saved.
        $this->putJson('/api/settings', ['settings' => [['key' => ApiTokens::SETTING_ENABLED, 'value' => 'false']]], $this->jwt($this->user(['admin' => true])))
            ->assertOk();

        $this->getJson('/api/v1/me', $this->bearer($plain))->assertStatus(403)->assertJsonPath('code', 'API_TOKENS_DISABLED');
        $this->upload($plain)->assertStatus(403);
        $this->hook('pre-create', ['Size' => 10, 'MetaData' => []], $plain)->assertStatus(401);

        // No new tokens, but the old ones are still listed and can be revoked.
        $this->postJson('/api/users/me/api-tokens', ['name' => 'x', 'abilities' => self::ALL, 'password' => self::PASSWORD], $this->jwt($user))
            ->assertStatus(403)->assertJsonPath('code', 'API_TOKENS_DISABLED');
        $list = $this->getJson('/api/users/me/api-tokens', $this->jwt($user))->assertOk()
            ->assertJsonPath('data.enabled', false)
            ->assertJsonCount(1, 'data.tokens');
        $this->deleteJson('/api/users/me/api-tokens/' . $list->json('data.tokens.0.id'), [], $this->jwt($user))->assertOk();

        // Turning it back on brings the surviving tokens back.
        $plain = $this->token($user);
        $this->setting(ApiTokens::SETTING_ENABLED, 'true');
        $this->getJson('/api/v1/me', $this->bearer($plain))->assertOk();
    }

    public function test_tokens_follow_the_account_checks_a_sign_in_makes(): void
    {
        $inactive = $this->user(['active' => false]);
        $this->getJson('/api/v1/me', $this->bearer($this->token($inactive)))
            ->assertStatus(403)->assertJsonPath('code', 'ACCOUNT_INACTIVE');
        $this->upload($this->token($inactive))->assertStatus(403);

        $guest = $this->user(['is_guest' => true]);
        $this->getJson('/api/v1/me', $this->bearer($this->token($guest)))
            ->assertStatus(403)->assertJsonPath('code', 'API_TOKENS_NOT_AVAILABLE');

        $mustChange = $this->user(['must_change_password' => true]);
        $this->getJson('/api/v1/me', $this->bearer($this->token($mustChange)))
            ->assertStatus(403)->assertJsonPath('code', 'PASSWORD_CHANGE_REQUIRED');

        // Deactivating an account stops a token that was working.
        $user = $this->user();
        $plain = $this->token($user);
        $this->getJson('/api/v1/me', $this->bearer($plain))->assertOk();
        $user->active = false;
        $user->save();
        $this->getJson('/api/v1/me', $this->bearer($plain))->assertStatus(403);

        $this->assertSame(0, Share::count());
    }

    public function test_a_required_second_factor_that_is_not_set_up_stops_the_token(): void
    {
        $user = $this->user();
        $ssoOnly = $this->user(['password_set' => false]);
        $plain = $this->token($user);
        $ssoPlain = $this->token($ssoOnly);

        $this->setting('mfa_required_for', 'everyone');

        $this->getJson('/api/v1/me', $this->bearer($plain))
            ->assertStatus(403)->assertJsonPath('code', 'TWO_FACTOR_SETUP_REQUIRED');
        // The policy doesn't apply to external sign-ins, so not here either.
        $this->getJson('/api/v1/me', $this->bearer($ssoPlain))->assertOk();

        $user->totp_enabled_at = now();
        $user->save();
        $this->getJson('/api/v1/me', $this->bearer($plain))->assertOk();
    }

    public function test_a_password_change_leaves_api_tokens_alone(): void
    {
        $user = $this->user();
        $plain = $this->token($user);
        $jwt = $this->jwt($user);

        $user->revokeTokens();

        $this->fresh()->getJson('/api/users/me', $jwt)->assertStatus(401);
        $this->getJson('/api/v1/me', $this->bearer($plain))->assertOk();
    }

    // ----- other people's shares -----

    private function shareFor(User $owner, array $attributes = []): Share
    {
        return Share::create($attributes + [
            'user_id' => $owner->id,
            'name' => 'Report',
            'path' => $owner->id . '/share-' . uniqid(),
            'long_id' => 'share-' . uniqid(),
            'size' => 12,
            'file_count' => 1,
            'download_count' => 0,
            'expires_at' => Carbon::now()->addDays(3),
            'status' => 'ready',
        ]);
    }

    public function test_a_token_cannot_see_or_change_another_users_shares(): void
    {
        $owner = $this->user();
        $share = $this->shareFor($owner);

        // An admin's token gets no admin rights.
        foreach ([$this->user(), $this->user(['admin' => true])] as $other) {
            $plain = $this->token($other);

            $this->getJson('/api/v1/shares', $this->bearer($plain))->assertOk()->assertJsonCount(0, 'data.shares');
            $this->getJson('/api/v1/shares/' . $share->id, $this->bearer($plain))->assertStatus(404);
            $this->postJson('/api/v1/shares/' . $share->id . '/expire', [], $this->bearer($plain))->assertStatus(404);
            $this->postJson('/api/v1/shares/' . $share->id . '/extend', ['expires_in' => '1d'], $this->bearer($plain))->assertStatus(404);
            $this->postJson('/api/v1/shares/' . $share->id . '/download-limit', ['download_limit' => 1], $this->bearer($plain))->assertStatus(404);
            $this->deleteJson('/api/v1/shares/' . $share->id, [], $this->bearer($plain))->assertStatus(404);
        }

        $share->refresh();
        $this->assertSame('ready', $share->status);
        $this->assertFalse($share->expired);
        $this->assertNull($share->download_limit);
    }

    public function test_listing_shares_is_paginated_and_only_shows_your_own(): void
    {
        $user = $this->user();
        $this->shareFor($this->user());
        for ($i = 0; $i < 3; $i++) {
            $this->shareFor($user, ['name' => 'Share ' . $i, 'created_at' => now()->subMinutes(10 - $i)]);
        }
        $this->shareFor($user, ['name' => 'Gone', 'status' => 'deleted', 'created_at' => now()->subHour()]);
        $plain = $this->token($user, [ApiTokens::SHARES_READ]);

        $first = $this->getJson('/api/v1/shares?per_page=2', $this->bearer($plain))->assertOk();
        $first->assertJsonCount(2, 'data.shares')
            ->assertJsonPath('data.shares.0.name', 'Share 2')
            ->assertJsonPath('data.pagination.total', 3)
            ->assertJsonPath('data.pagination.last_page', 2);

        $this->getJson('/api/v1/shares?per_page=2&page=2', $this->bearer($plain))->assertOk()
            ->assertJsonCount(1, 'data.shares')
            ->assertJsonPath('data.shares.0.name', 'Share 0');

        $this->getJson('/api/v1/shares?include_deleted=1', $this->bearer($plain))->assertOk()
            ->assertJsonPath('data.pagination.total', 4);
    }

    public function test_a_share_received_through_an_invite_shows_as_received(): void
    {
        $user = $this->user();
        $invite = ReverseShareInvite::create([
            'user_id' => $user->id,
            'recipient_name' => 'Friend',
            'recipient_email' => 'friend@example.com',
            'expires_at' => now()->addDays(7),
        ]);
        $share = $this->shareFor($this->user());
        $share->user_id = null;
        $share->invite_id = $invite->id;
        $share->save();

        $this->getJson('/api/v1/shares/' . $share->id, $this->bearer($this->token($user)))
            ->assertOk()
            ->assertJsonPath('data.share.received', true);
    }

    // ----- creating shares -----

    public function test_uploading_one_file_returns_a_working_share_url(): void
    {
        $user = $this->user();
        $this->setting('application_url', 'https://files.example.com');

        $response = $this->upload($this->token($user, [ApiTokens::SHARES_CREATE]), [
            'file' => UploadedFile::fake()->createWithContent('build output.txt', 'the build output'),
            'name' => 'Nightly build',
            'description' => 'From CI',
            'expires_in' => '2d',
            'download_limit' => 5,
        ])->assertStatus(201);

        $share = Share::sole();
        $this->assertSame($user->id, (int) $share->user_id);
        $this->assertSame(5, (int) $share->download_limit);
        $this->assertEqualsWithDelta(now()->addDays(2)->timestamp, $share->expires_at->timestamp, 60);

        $response->assertJsonPath('status', 'success')
            ->assertJsonPath('url', 'https://files.example.com/shares/' . $share->long_id)
            ->assertJsonPath('data.share.url', 'https://files.example.com/shares/' . $share->long_id)
            ->assertJsonPath('data.share.download_url', 'https://files.example.com/api/shares/' . $share->long_id . '/download')
            ->assertJsonPath('data.share.id', $share->id)
            ->assertJsonPath('data.share.long_id', $share->long_id)
            ->assertJsonPath('data.share.name', 'Nightly build')
            ->assertJsonPath('data.share.password_protected', false)
            ->assertJsonPath('data.share.download_limit', 5)
            ->assertJsonPath('data.share.file_count', 1)
            ->assertJsonPath('data.share.files.0.name', 'build output.txt')
            ->assertJsonPath('data.share.files.0.size', 16);

        // The file is where every other share keeps its files, with the
        // same records and background jobs.
        $file = $share->files()->sole();
        $this->assertNotNull($file->storage_id);
        $this->assertNull($file->temp_path);
        $this->assertSame('the build output', file_get_contents(storage_path('app/shares/' . $share->path . '/' . $file->name)));
        $this->assertSame(0, UploadSession::count());
        Queue::assertPushed(ComputeFileChecksums::class);

        // The link works for someone who isn't signed in.
        $this->fresh()->getJson('/api/shares/' . $share->long_id)->assertOk()->assertJsonPath('data.share.name', 'Nightly build');
        $download = $this->fresh()->get('/api/shares/' . $share->long_id . '/download')->assertOk();
        $this->assertSame('the build output', $download->streamedContent());

        // And the owner sees it through the API.
        $read = $this->token($user, [ApiTokens::SHARES_READ]);
        $this->getJson('/api/v1/shares/' . $share->id, $this->bearer($read))->assertOk()
            ->assertJsonPath('data.share.download_count', 1);
    }

    public function test_several_files_make_one_share_and_duplicate_names_are_kept_apart(): void
    {
        $user = $this->user();

        $response = $this->upload($this->token($user), [
            'files' => [
                UploadedFile::fake()->createWithContent('a.txt', 'first'),
                UploadedFile::fake()->createWithContent('a.txt', 'second'),
                UploadedFile::fake()->createWithContent('../../evil.php', 'third'),
            ],
        ])->assertStatus(201);

        $share = Share::sole();
        $response->assertJsonPath('data.share.file_count', 3);
        $names = $share->files()->orderBy('id')->pluck('name')->all();
        $this->assertSame(['a.txt', 'a (2).txt', 'evil.php'], $names);

        $folder = storage_path('app/shares/' . $share->path);
        $this->assertSame('first', file_get_contents($folder . '/a.txt'));
        $this->assertSame('second', file_get_contents($folder . '/a (2).txt'));
        $this->assertSame('third', file_get_contents($folder . '/evil.php'));
    }

    public function test_the_default_expiry_is_used_when_none_is_given(): void
    {
        $this->upload($this->token($this->user()))->assertStatus(201);

        $this->assertEqualsWithDelta(now()->addDays(7)->timestamp, Share::sole()->expires_at->timestamp, 60);
    }

    public function test_expiry_past_the_maximum_is_refused_also_for_an_admin(): void
    {
        // The seeded maximum is 10 days.
        foreach ([$this->user(), $this->user(['admin' => true])] as $user) {
            $plain = $this->token($user);
            $this->upload($plain, ['expires_in' => '11d'])->assertStatus(422)->assertJsonPath('data.max_expiry_days', 10);
            $this->upload($plain, ['expires_at' => now()->addDays(30)->toIso8601String()])->assertStatus(422);
        }

        $this->upload($this->token($this->user()), ['expires_at' => now()->subDay()->toIso8601String()])->assertStatus(422);
        $this->assertSame(0, Share::count());
        $this->assertSame(0, UploadSession::count());

        // Right at the maximum is fine.
        $this->upload($this->token($this->user()), ['expires_in' => '10d'])->assertStatus(201);
        $this->upload($this->token($this->user()), ['expires_at' => now()->addDays(9)->toIso8601String()])->assertStatus(201);
    }

    public function test_expires_in_is_parsed(): void
    {
        $this->assertSame(1800, ExpiresIn::seconds('30m'));
        $this->assertSame(12 * 3600, ExpiresIn::seconds('12h'));
        $this->assertSame(7 * 86400, ExpiresIn::seconds('7d'));
        $this->assertSame(14 * 86400, ExpiresIn::seconds('2w'));
        $this->assertSame(86400, ExpiresIn::seconds(' 1 D '));

        foreach (['', '7', 'd', '0d', '-1d', '1.5d', '7 days', '1y', '99999w', '7d; drop', null, ['7d']] as $bad) {
            $this->assertNull(ExpiresIn::seconds($bad), json_encode($bad) . ' should not parse');
        }

        $plain = $this->token($this->user());
        $this->upload($plain, ['expires_in' => '12h'])->assertStatus(201);
        $this->assertEqualsWithDelta(now()->addHours(12)->timestamp, Share::sole()->expires_at->timestamp, 60);

        $this->upload($plain, ['expires_in' => 'soon'])->assertStatus(422)->assertJsonStructure(['data' => ['errors' => ['expires_in']]]);
        $this->upload($plain, ['expires_in' => '1d', 'expires_at' => now()->addDay()->toIso8601String()])->assertStatus(422);
        $this->assertSame(1, Share::count());
    }

    public function test_files_larger_than_the_maximum_share_size_are_refused(): void
    {
        $this->setting('max_share_size', '1');
        $this->setting('max_share_size_unit', 'MB');
        $plain = $this->token($this->user());

        $this->upload($plain, ['file' => UploadedFile::fake()->create('big.bin', 1025)])
            ->assertStatus(413)
            ->assertJsonPath('data.max_share_size', 1024 * 1024);

        // Two files that only break the limit together.
        $this->upload($plain, ['files' => [
            UploadedFile::fake()->create('a.bin', 600),
            UploadedFile::fake()->create('b.bin', 600),
        ]])->assertStatus(413);

        $this->assertSame(0, Share::count());
        $this->assertSame(0, UploadSession::count());

        $this->upload($plain, ['file' => UploadedFile::fake()->create('ok.bin', 1000)])->assertStatus(201);
    }

    public function test_a_restricted_user_cannot_create_a_share(): void
    {
        $plain = $this->token($this->user(['is_restricted' => true]));

        $this->upload($plain)->assertStatus(403)->assertJsonPath('message', 'Restricted users cannot create shares');
        $this->hook('pre-create', ['Size' => 10, 'MetaData' => []], $plain)->assertStatus(401);

        $this->assertSame(0, Share::count());
        $this->assertSame(0, UploadSession::count());
    }

    public function test_a_password_protects_the_share(): void
    {
        $response = $this->upload($this->token($this->user()), ['password' => 'open sesame'])->assertStatus(201);
        $response->assertJsonPath('data.share.password_protected', true);
        $this->assertStringNotContainsString('open sesame', $response->getContent());

        $share = Share::sole();
        $this->assertNotSame('open sesame', $share->password);

        // Without the password the share page gets nothing but "locked".
        $this->fresh()->getJson('/api/shares/' . $share->long_id)->assertOk()->assertJsonPath('data.share.locked', true);
        $this->fresh()->getJson('/api/shares/' . $share->long_id, ['X-Share-Password' => 'wrong'])->assertStatus(401);
        $this->fresh()->getJson('/api/shares/' . $share->long_id, ['X-Share-Password' => 'open sesame'])
            ->assertOk()->assertJsonPath('data.share.files.0.name', 'build.txt');
        $this->assertNotSame(200, $this->fresh()->get('/api/shares/' . $share->long_id . '/download')->getStatusCode());
    }

    public function test_recipients_are_emailed(): void
    {
        $plain = $this->token($this->user());

        $this->upload($plain, ['recipients' => [['email' => 'not-an-email']]])->assertStatus(422);
        Queue::assertNotPushed(sendEmail::class);

        $this->upload($plain, ['recipients' => [['email' => 'Sam@Example.com', 'name' => 'Sam'], ['email' => 'kim@example.com']]])
            ->assertStatus(201);
        Queue::assertPushed(sendEmail::class, 2);
    }

    public function test_a_request_needs_files_or_upload_ids(): void
    {
        $plain = $this->token($this->user());

        $this->postJson('/api/v1/shares', ['name' => 'Empty'], $this->bearer($plain))->assertStatus(422);
        $this->upload($plain, [
            'file' => UploadedFile::fake()->createWithContent('a.txt', 'a'),
            'upload_ids' => ['abc123'],
        ])->assertStatus(422);
        $this->upload($plain, ['upload_ids' => ['../../etc/passwd']])->assertStatus(422);

        $this->assertSame(0, Share::count());
    }

    public function test_an_api_upload_does_not_answer_a_reverse_share_invite(): void
    {
        $user = $this->user();
        $invite = ReverseShareInvite::create([
            'user_id' => $this->user()->id,
            'guest_user_id' => $user->id,
            'recipient_name' => $user->name,
            'recipient_email' => $user->email,
            'expires_at' => now()->addDays(7),
        ]);
        $invite->used_at = now();
        $invite->save();

        $this->upload($this->token($user))->assertStatus(201);

        $this->assertNull(Share::sole()->invite_id);
        $this->assertNull($invite->fresh()->completed_at);
        Queue::assertNotPushed(sendEmail::class);
    }

    // ----- tusd -----

    public function test_the_tusd_hook_takes_a_token_with_the_create_scope_only(): void
    {
        $user = $this->user();
        $upload = ['Size' => 100, 'MetaData' => ['filename' => 'a.bin']];

        $this->hook('pre-create', $upload, $this->token($user, [ApiTokens::SHARES_CREATE]))->assertOk()->assertJsonPath('ok', true);

        $this->hook('pre-create', $upload, $this->token($user, [ApiTokens::SHARES_READ, ApiTokens::SHARES_MANAGE]))->assertStatus(401);
        $this->hook('pre-create', $upload, $this->token($user, self::ALL, now()->subMinute()))->assertStatus(401);
        $this->hook('pre-create', $upload, 'erugo_notarealtoken')->assertStatus(401);
        $this->hook('pre-create', $upload, $this->token($this->user(['active' => false])))->assertStatus(401);
        $this->hook('pre-create', $upload, $this->token($this->user(['is_guest' => true])))->assertStatus(401);

        // A browser session still works as before.
        $this->hook('pre-create', $upload, JWTAuth::fromUser($user))->assertOk();
    }

    public function test_the_upload_size_limit_applies_to_token_uploads_through_tusd(): void
    {
        $this->setting('max_share_size', '1');
        $this->setting('max_share_size_unit', 'MB');

        $this->hook('pre-create', ['Size' => 2 * 1024 * 1024, 'MetaData' => []], $this->token($this->user()))->assertStatus(413);
    }

    public function test_a_share_can_be_made_from_uploads_sent_through_tusd(): void
    {
        $user = $this->user();
        $plain = $this->token($user, [ApiTokens::SHARES_CREATE]);

        $first = $this->tusUpload($plain, 'big.bin', 'sent through tusd');
        $second = $this->tusUpload($plain, 'notes.txt', 'more');
        $this->assertSame(2, UploadSession::where('user_id', $user->id)->where('status', 'complete')->count());

        $response = $this->upload($plain, ['upload_ids' => [$first, $second], 'expires_in' => '1d'])->assertStatus(201);
        $response->assertJsonPath('data.share.file_count', 2);

        $share = Share::sole();
        $this->assertSame($user->id, (int) $share->user_id);
        $this->assertSame('sent through tusd', file_get_contents(storage_path('app/shares/' . $share->path . '/big.bin')));
        $this->assertSame(0, UploadSession::count());
    }

    public function test_a_token_cannot_claim_another_users_uploads(): void
    {
        $owner = $this->user();
        $thief = $this->user();
        $uploadId = $this->tusUpload($this->token($owner));

        $this->upload($this->token($thief), ['upload_ids' => [$uploadId]])->assertStatus(400);

        $this->assertSame(0, Share::count());
        $this->assertSame(1, UploadSession::where('user_id', $owner->id)->count());
        $this->assertFileExists(storage_path('app/uploads/' . $uploadId));

        // The owner still can.
        $this->upload($this->token($owner), ['upload_ids' => [$uploadId]])->assertStatus(201);
    }

    // ----- managing shares -----

    public function test_a_share_can_be_expired_extended_limited_and_deleted(): void
    {
        $user = $this->user();
        $share = $this->shareFor($user);
        $plain = $this->token($user, [ApiTokens::SHARES_MANAGE]);
        $uri = '/api/v1/shares/' . $share->id;

        // expires_in adds to the current expiry date.
        $this->postJson($uri . '/extend', ['expires_in' => '2d'], $this->bearer($plain))->assertOk();
        $this->assertEqualsWithDelta(now()->addDays(5)->timestamp, $share->fresh()->expires_at->timestamp, 60);

        $this->postJson($uri . '/extend', ['expires_at' => now()->addDays(8)->toIso8601String()], $this->bearer($plain))->assertOk();
        $this->assertEqualsWithDelta(now()->addDays(8)->timestamp, $share->fresh()->expires_at->timestamp, 60);

        // Past the 10 day maximum, counted from now.
        $this->postJson($uri . '/extend', ['expires_in' => '1w'], $this->bearer($plain))
            ->assertStatus(422)->assertJsonPath('data.max_expiry_days', 10);
        $this->postJson($uri . '/extend', ['expires_in' => 'forever'], $this->bearer($plain))->assertStatus(422);

        $this->postJson($uri . '/download-limit', ['download_limit' => 3], $this->bearer($plain))
            ->assertOk()->assertJsonPath('data.share.download_limit', 3);
        $this->postJson($uri . '/download-limit', ['download_limit' => 0], $this->bearer($plain))->assertStatus(422);
        $this->postJson($uri . '/download-limit', [], $this->bearer($plain))->assertStatus(422);
        $this->postJson($uri . '/download-limit', ['download_limit' => null], $this->bearer($plain))
            ->assertOk()->assertJsonPath('data.share.download_limit', null);

        $this->postJson($uri . '/expire', [], $this->bearer($plain))->assertOk()->assertJsonPath('data.share.expired', true);
        $this->assertTrue($share->fresh()->expired);

        // Deleting goes through the pending-deletion flow.
        $this->deleteJson($uri, [], $this->bearer($plain))->assertOk()->assertJsonPath('data.share.status', 'pending_deletion');
        $share->refresh();
        $this->assertSame('pending_deletion', $share->status);
        $this->assertSame('user', $share->deletion_requested_by);
        $this->fresh()->getJson('/api/shares/' . $share->long_id)->assertStatus(404);

        $this->deleteJson($uri, [], $this->bearer($plain))->assertOk();
        $this->postJson($uri . '/extend', ['expires_in' => '1d'], $this->bearer($plain))->assertStatus(422);
        $this->postJson($uri . '/expire', [], $this->bearer($plain))->assertStatus(422);

        // Once the files are gone, deleting again removes the record.
        $share->status = 'deleted';
        $share->save();
        $this->deleteJson($uri, [], $this->bearer($plain))->assertOk();
        $this->assertNull(Share::find($share->id));
    }

    public function test_an_admins_token_cannot_remove_the_expiry_date(): void
    {
        $admin = $this->user(['admin' => true]);
        $share = $this->shareFor($admin);

        $this->postJson('/api/v1/shares/' . $share->id . '/extend', ['unlimited' => true, 'expires_in' => '30d'], $this->bearer($this->token($admin)))
            ->assertStatus(422);

        $this->assertNotNull($share->fresh()->expires_at);
    }

    public function test_a_token_can_send_a_reverse_share_invite(): void
    {
        $this->setting('allow_reverse_shares', 'true');
        $user = $this->user();

        $this->postJson('/api/v1/reverse-shares/invites', [
            'recipient_name' => 'Friend',
            'recipient_email' => 'friend@example.com',
            'message' => 'Send me the files',
        ], $this->bearer($this->token($user, [ApiTokens::REVERSE_SHARES_CREATE])))->assertOk();

        $this->assertSame($user->id, (int) ReverseShareInvite::sole()->user_id);
        Queue::assertPushed(sendEmail::class);

        $restricted = $this->token($this->user(['is_restricted' => true]));
        $this->postJson('/api/v1/reverse-shares/invites', ['recipient_name' => 'x', 'recipient_email' => 'x@example.com'], $this->bearer($restricted))
            ->assertStatus(403);
    }

    // ----- deleting users, and admins -----

    public function test_tokens_go_when_the_user_is_deleted(): void
    {
        $admin = $this->user(['admin' => true]);
        $user = $this->user();
        $plain = $this->token($user);
        $this->token($user);
        $adminToken = $this->token($admin);

        $this->deleteJson('/api/users/' . $user->id, [], $this->jwt($admin))->assertOk();

        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count());
        $this->getJson('/api/v1/me', $this->bearer($plain))->assertStatus(401);
        $this->getJson('/api/v1/me', $this->bearer($adminToken))->assertOk();

        // The mobile app's API deletes users too.
        $other = $this->user();
        $this->token($other);
        $this->deleteJson('/api/app/v1/users/' . $other->id, [], $this->jwt($admin))->assertOk();
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $other->id)->count());
        $this->assertSame(1, DB::table('personal_access_tokens')->count());
    }

    public function test_an_admin_can_see_token_counts_and_revoke_a_users_tokens(): void
    {
        $admin = $this->user(['admin' => true]);
        $user = $this->user();
        $plain = $this->token($user);
        $this->token($user);

        $users = collect($this->getJson('/api/users', $this->jwt($admin))->assertOk()->json('data.users'));
        $this->assertSame(2, $users->firstWhere('id', $user->id)['api_tokens_count']);
        $this->assertSame(0, $users->firstWhere('id', $admin->id)['api_tokens_count']);

        $this->deleteJson('/api/users/' . $user->id . '/api-tokens', [], $this->jwt($user))->assertStatus(403);
        $this->getJson('/api/v1/me', $this->bearer($plain))->assertOk();

        $this->deleteJson('/api/users/' . $user->id . '/api-tokens', [], $this->jwt($admin))
            ->assertOk()->assertJsonPath('data.revoked', 2);
        $this->getJson('/api/v1/me', $this->bearer($plain))->assertStatus(401);
    }

    public function test_a_forced_password_reset_deletes_the_users_tokens(): void
    {
        $admin = $this->user(['admin' => true]);
        $user = $this->user();
        $plain = $this->token($user);

        $this->postJson('/api/users/' . $user->id . '/force-reset-password', [], $this->jwt($admin))->assertOk();

        $this->assertSame(0, $user->tokens()->count());

        // Setting the new password doesn't bring the token back.
        $user->forceFill(['must_change_password' => false])->save();
        $this->getJson('/api/v1/me', $this->bearer($plain))->assertStatus(401);
    }

    public function test_resetting_a_forgotten_password_deletes_the_users_tokens(): void
    {
        $user = $this->user();
        $plain = $this->token($user);
        $reset = \App\Services\PasswordTokens::createSetupToken($user);

        $this->fresh()->postJson('/api/auth/reset-password', [
            'email' => $user->email,
            'token' => $reset,
            'password' => 'another-horse-2',
            'password_confirmation' => 'another-horse-2',
        ])->assertOk();

        $this->assertSame(0, $user->tokens()->count());
        $this->getJson('/api/v1/me', $this->bearer($plain))->assertStatus(401);
    }

    public function test_wrong_tokens_from_an_address_do_not_lock_out_a_valid_one(): void
    {
        $plain = $this->token($this->user());

        for ($i = 0; $i < 25; $i++) {
            $this->getJson('/api/v1/me', $this->bearer('erugo_' . str_repeat('x', 40)));
        }

        $this->getJson('/api/v1/me', $this->bearer('erugo_' . str_repeat('x', 40)))->assertStatus(429);
        $this->getJson('/api/v1/me', $this->bearer($plain))->assertOk();
    }

    public function test_a_stored_value_that_is_not_true_counts_as_off(): void
    {
        foreach (['0', 'off', ''] as $value) {
            $this->setting(ApiTokens::SETTING_ENABLED, $value);
            $this->assertFalse(ApiTokens::enabled(), "'{$value}' should count as off");
        }

        $this->setting(ApiTokens::SETTING_ENABLED, 'true');
        $this->assertTrue(ApiTokens::enabled());
    }

    public function test_the_on_off_settings_only_take_true_or_false(): void
    {
        $admin = $this->user(['admin' => true]);

        foreach ([ApiTokens::SETTING_ENABLED, 'notification_channels_user_enabled', 'notification_channels_allow_private'] as $key) {
            $this->putJson('/api/settings', ['settings' => [['key' => $key, 'value' => '0']]], $this->jwt($admin))
                ->assertStatus(422);
            $this->putJson('/api/settings', ['settings' => [['key' => $key, 'value' => 'false']]], $this->jwt($admin))
                ->assertOk();
        }
    }

    public function test_a_queued_email_does_not_carry_the_users_secrets(): void
    {
        $user = $this->user();
        $plain = $this->token($user);
        $this->getJson('/api/v1/me', $this->bearer($plain))->assertOk();

        // The user as /api/v1 leaves it: with the token it signed in with.
        $signedIn = \Illuminate\Support\Facades\Auth::user();
        $this->assertNotNull($signedIn->currentAccessToken());
        $share = $this->shareFor($user);
        $share->setRelation('user', $signedIn);

        $job = new sendEmail('someone@example.com', \App\Mail\shareCreatedMail::class, [
            'user' => $signedIn,
            'share' => $share,
        ]);
        $stored = serialize($job);

        $this->assertStringNotContainsString($signedIn->currentAccessToken()->token, $stored);
        $this->assertStringNotContainsString($signedIn->getRawOriginal('password'), $stored);
        $this->assertSame($user->id, $job->mailableData['user']->id);
        $this->assertSame($user->email, $job->mailableData['share']->user->email);
        // The caller's own copy is left as it was.
        $this->assertNotNull($signedIn->currentAccessToken());
        $this->assertNotEmpty($signedIn->password);
    }
}
