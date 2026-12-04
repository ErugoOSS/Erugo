<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Support\UploadLayout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * Where the upload panel sits (upload_layout) and whether My Shares shows
 * beside it (upload_show_my_shares): the admin's default and each user's own
 * choice.
 */
class UploadLayoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
    }

    private function makeUser(string $email, array $flags = []): User
    {
        return User::createAccount([
            'name' => 'Test User',
            'email' => $email,
            'password' => 'password',
        ], $flags + ['active' => true]);
    }

    private function bearer(User $user): array
    {
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();
        $this->app['tymon.jwt.auth']->unsetToken();

        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user->fresh())];
    }

    public function test_defaults_are_seeded_and_reach_the_page(): void
    {
        $this->assertSame('left', Setting::where('key', 'upload_layout')->value('value'));
        $this->assertSame('false', Setting::where('key', 'upload_show_my_shares')->value('value'));

        $settings = json_decode(
            htmlspecialchars_decode(
                (string) str($this->get('/')->getContent())->match("/data-settings='([^']*)'/")
            ),
            true
        );

        $this->assertSame('left', $settings['upload_layout']);
        $this->assertFalse($settings['upload_show_my_shares']);
    }

    public function test_admin_can_set_the_default_layout(): void
    {
        $admin = $this->makeUser('admin@example.com', ['admin' => true]);

        $this->putJson('/api/settings', ['settings' => [
            ['key' => 'upload_layout', 'value' => 'docked_right'],
            ['key' => 'upload_show_my_shares', 'value' => 'true'],
        ]], $this->bearer($admin))->assertOk();

        $this->assertSame('docked_right', Setting::where('key', 'upload_layout')->value('value'));
        $this->assertSame('true', Setting::where('key', 'upload_show_my_shares')->value('value'));
    }

    public function test_admin_cannot_save_an_unknown_layout(): void
    {
        $admin = $this->makeUser('admin@example.com', ['admin' => true]);

        $this->putJson('/api/settings', ['settings' => [
            ['key' => 'upload_layout', 'value' => 'diagonal'],
        ]], $this->bearer($admin))
            ->assertStatus(422)
            ->assertJsonPath('errors.0.key', 'upload_layout');

        $this->assertSame('left', Setting::where('key', 'upload_layout')->value('value'));
    }

    public function test_non_admins_can_read_the_defaults(): void
    {
        $user = $this->makeUser('user@example.com');

        $this->getJson('/api/settings/upload_layout', $this->bearer($user))->assertOk();
        $this->getJson('/api/settings/upload_show_my_shares', $this->bearer($user))->assertOk();
    }

    public function test_user_can_pick_their_own_layout_and_go_back_to_the_default(): void
    {
        $user = $this->makeUser('user@example.com');

        $this->putJson('/api/users/me/preferences', [
            'upload_layout' => 'center',
            'upload_show_my_shares' => true,
        ], $this->bearer($user))
            ->assertOk()
            ->assertJsonPath('data.upload_layout', 'center')
            ->assertJsonPath('data.upload_show_my_shares', true);

        $this->getJson('/api/users/me', $this->bearer($user))
            ->assertOk()
            ->assertJsonPath('data.user.upload_layout', 'center')
            ->assertJsonPath('data.user.upload_show_my_shares', true);

        // null goes back to whatever the admin picked
        $this->putJson('/api/users/me/preferences', [
            'upload_layout' => null,
            'upload_show_my_shares' => null,
        ], $this->bearer($user))->assertOk();

        $user->refresh();
        $this->assertNull($user->upload_layout);
        $this->assertNull($user->upload_show_my_shares);
    }

    public function test_user_preferences_are_validated(): void
    {
        $user = $this->makeUser('user@example.com');

        $this->putJson('/api/users/me/preferences', [
            'upload_layout' => 'diagonal',
            'upload_show_my_shares' => null,
        ], $this->bearer($user))->assertStatus(422);

        $this->putJson('/api/users/me/preferences', [
            'upload_layout' => null,
            'upload_show_my_shares' => 'sometimes',
        ], $this->bearer($user))->assertStatus(422);

        $this->assertNull($user->fresh()->upload_layout);
    }

    public function test_preferences_need_a_signed_in_user(): void
    {
        $this->putJson('/api/users/me/preferences', [
            'upload_layout' => 'center',
            'upload_show_my_shares' => null,
        ])->assertStatus(401);
    }

    public function test_layout_list_matches_the_frontend(): void
    {
        $js = file_get_contents(base_path('resources/js/composables/useUploadLayout.js'));
        preg_match('/UPLOAD_LAYOUTS = \[([^\]]*)\]/', $js, $match);
        preg_match_all("/'([a-z_]+)'/", $match[1] ?? '', $values);

        $this->assertEqualsCanonicalizing(UploadLayout::LAYOUTS, $values[1]);
    }
}
