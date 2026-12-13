<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * A settings group and its sub-groups can be read as "system.*" in the path
 * or as "system?with_subgroups=1". The web UI uses the query form, because
 * IIS/ASP.NET rejects a `*` in the path with 400 Bad Request (#286). The path
 * form must keep working for other clients.
 */
class SettingsGroupReadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
    }

    private function headers(bool $admin): array
    {
        $user = User::createAccount([
            'name' => $admin ? 'Admin' : 'User',
            'email' => 'user' . uniqid() . '@example.com',
            'password' => 'password',
        ], ['active' => true, 'admin' => $admin]);

        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user)];
    }

    private function keys(string $uri, array $headers): array
    {
        return collect($this->getJson($uri, $headers)->assertOk()->json('data.settings'))
            ->pluck('key')
            ->sort()
            ->values()
            ->all();
    }

    private function expectedKeys(string $group): array
    {
        return Setting::query()
            ->where('group', $group)
            ->orWhere('group', 'LIKE', $group . '.%')
            ->pluck('key')
            ->sort()
            ->values()
            ->all();
    }

    public function test_query_form_returns_the_group_and_its_sub_groups(): void
    {
        $headers = $this->headers(true);

        foreach (['system', 'ui'] as $group) {
            $keys = $this->keys("/api/settings/group/{$group}?with_subgroups=1", $headers);

            $this->assertSame($this->expectedKeys($group), $keys);
            $this->assertGreaterThan(Setting::where('group', $group)->count(), count($keys));
        }
    }

    public function test_wildcard_path_form_still_works_and_matches_the_query_form(): void
    {
        foreach ([true, false] as $admin) {
            $headers = $this->headers($admin);

            foreach (['system', 'ui', 'system.emails'] as $group) {
                $this->assertSame(
                    $this->keys("/api/settings/group/{$group}.*", $headers),
                    $this->keys("/api/settings/group/{$group}?with_subgroups=1", $headers),
                    "{$group}.* and {$group}?with_subgroups=1 differ (admin: " . var_export($admin, true) . ')'
                );
            }
        }
    }

    public function test_without_the_parameter_only_the_exact_group_is_returned(): void
    {
        $headers = $this->headers(true);
        $exact = Setting::where('group', 'system')->pluck('key')->sort()->values()->all();

        $this->assertSame($exact, $this->keys('/api/settings/group/system', $headers));
        $this->assertSame($exact, $this->keys('/api/settings/group/system?with_subgroups=0', $headers));
    }

    public function test_query_form_still_leaves_out_admin_only_settings_for_users(): void
    {
        $keys = $this->keys('/api/settings/group/system?with_subgroups=1', $this->headers(false));

        $this->assertNotContains('smtp_password', $keys);
        $this->assertNotContains('smtp_username', $keys);
        $this->assertNotContains('smtp_host', $keys);
    }

    public function test_query_form_needs_a_signed_in_user(): void
    {
        $this->getJson('/api/settings/group/system?with_subgroups=1')->assertUnauthorized();
    }
}
