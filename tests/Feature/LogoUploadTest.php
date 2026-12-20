<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

// Laravel 12 stopped the image rule accepting SVG. Logos have always taken
// PNG or SVG, so the rule says image:allow_svg.
//
// SVG logos are kept as images/logo.svg, which Caddy serves for
// /images/logo.png. They used to be written to logo.png and never showed.
class LogoUploadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Storage::fake('public');
    }

    private const SVG = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10"/></svg>';
    private const PNG_B64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private function upload(string $name, string $contents)
    {
        $admin = User::where('email', 'admin@example.com')->first() ?? User::createAccount([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'password',
        ], ['active' => true, 'admin' => true]);

        $path = tempnam(sys_get_temp_dir(), 'logo');
        file_put_contents($path, $contents);

        return $this->withHeader('Authorization', 'Bearer ' . JWTAuth::fromUser($admin))
            ->post('/api/settings/logo', ['logo' => new UploadedFile($path, $name, null, null, true)], ['Accept' => 'application/json']);
    }

    public function test_svg_logo_is_accepted(): void
    {
        $this->upload('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10"/></svg>')
            ->assertOk();
    }

    public function test_png_logo_is_accepted(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $this->upload('logo.png', $png)->assertOk();
    }

    public function test_text_file_is_rejected(): void
    {
        $this->upload('logo.png', 'not an image')->assertStatus(422);
    }

    public function test_svg_logo_is_stored_as_svg_and_a_png_replaces_it(): void
    {
        Storage::disk('public')->put('images/_default-logo.png', base64_decode(self::PNG_B64));
        Storage::disk('public')->put('images/logo.png', base64_decode(self::PNG_B64));

        $this->upload('logo.svg', self::SVG)->assertOk();
        Storage::disk('public')->assertExists('images/logo.svg');
        $this->assertSame(self::SVG, Storage::disk('public')->get('images/logo.svg'));

        // The app API serves it as an SVG, with the SVG policy.
        $this->get('/api/app/v1/branding/logo')
            ->assertOk()
            ->assertHeader('Content-Type', 'image/svg+xml')
            ->assertHeader('Content-Security-Policy', \App\Http\Controllers\SettingsController::SVG_CSP);

        $this->upload('logo.png', base64_decode(self::PNG_B64))->assertOk();
        Storage::disk('public')->assertMissing('images/logo.svg');
        $this->get('/api/app/v1/branding/logo')->assertOk()->assertHeader('Content-Type', 'image/png');
    }

    public function test_resetting_the_logo_removes_an_svg_logo(): void
    {
        Storage::disk('public')->put('images/_default-logo.png', base64_decode(self::PNG_B64));
        $this->upload('logo.svg', self::SVG)->assertOk();

        $this->delete('/api/settings/logo', [], ['Accept' => 'application/json'])->assertOk();

        Storage::disk('public')->assertMissing('images/logo.svg');
        $this->assertSame(base64_decode(self::PNG_B64), Storage::disk('public')->get('images/logo.png'));
    }

    public function test_app_config_reports_a_custom_logo_only_when_one_is_set(): void
    {
        $hasCustomLogo = fn () => $this->getJson('/api/app/v1/config')->assertOk()->json('data.branding.has_custom_logo');
        $disk = Storage::disk('public');
        // What the container start leaves: the default, copied to logo.png.
        $disk->put('images/_default-logo.png', base64_decode(self::PNG_B64));
        $disk->put('images/logo.png', base64_decode(self::PNG_B64));
        $this->assertFalse($hasCustomLogo());

        // Same size as the default, different pixel.
        $this->upload('logo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP4z8DwHwAFAAH/VscvDQAAAABJRU5ErkJggg=='))->assertOk();
        $this->assertTrue($hasCustomLogo());

        $this->delete('/api/settings/logo', [], ['Accept' => 'application/json'])->assertOk();
        $this->assertFalse($hasCustomLogo());

        $this->upload('logo.svg', self::SVG)->assertOk();
        $this->assertTrue($hasCustomLogo());

        $this->delete('/api/settings/logo', [], ['Accept' => 'application/json'])->assertOk();
        $this->assertFalse($hasCustomLogo());
    }

    public function test_upgrade_moves_an_svg_saved_as_logo_png(): void
    {
        $disk = Storage::disk('public');
        $disk->put('images/_default-logo.png', base64_decode(self::PNG_B64));
        $disk->put('images/logo.png', "<?xml version=\"1.0\"?>\n" . self::SVG);

        (require database_path('migrations/2026_12_03_000000_move_svg_logo_out_of_logo_png.php'))->up();

        $this->assertStringContainsString('<svg', $disk->get('images/logo.svg'));
        $this->assertSame(base64_decode(self::PNG_B64), $disk->get('images/logo.png'));
    }

    public function test_upgrade_leaves_a_real_png_logo_alone(): void
    {
        $disk = Storage::disk('public');
        $disk->put('images/logo.png', base64_decode(self::PNG_B64));

        (require database_path('migrations/2026_12_03_000000_move_svg_logo_out_of_logo_png.php'))->up();

        $disk->assertMissing('images/logo.svg');
    }
}
