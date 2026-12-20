<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\EmailConfigService;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Tests\TestCase;

/**
 * Issue #129: with SMTP encryption set to "None", Erugo still upgraded to
 * STARTTLS whenever the server offered it, and failed against relays with a
 * certificate PHP couldn't verify. "None" now sends plain SMTP when no
 * credentials are configured; with credentials it keeps upgrading.
 */
class SmtpNoEncryptionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function transportFor(?string $encryption, int $port = 25, ?string $username = null, ?string $password = null): EsmtpTransport
    {
        $settings = [
            'smtp_host' => 'relay.example.com',
            'smtp_port' => (string) $port,
            'smtp_encryption' => $encryption,
            'smtp_username' => $username,
            'smtp_password' => $password,
        ];
        foreach ($settings as $key => $value) {
            Setting::updateOrCreate(['key' => $key], ['value' => $value]);
        }
        app(SettingsService::class)->clearCache();
        (new SettingsService())->clearCache();

        $transport = (new EmailConfigService())->configureMailer()->getSymfonyTransport();
        $this->assertInstanceOf(EsmtpTransport::class, $transport);

        return $transport;
    }

    public function test_none_from_the_settings_screen_sends_plain_smtp(): void
    {
        $this->assertFalse($this->transportFor('')->isAutoTls());
    }

    public function test_none_from_the_api_sends_plain_smtp(): void
    {
        $this->assertFalse($this->transportFor('none')->isAutoTls());
    }

    public function test_none_with_credentials_still_upgrades_with_starttls(): void
    {
        // Without TLS the password would go out in plain text.
        $this->assertTrue($this->transportFor('', 587, 'mailer', 'secret')->isAutoTls());
        $this->assertTrue($this->transportFor('none', 587, 'mailer', 'secret')->isAutoTls());
    }

    public function test_none_with_only_a_username_sends_plain_smtp(): void
    {
        // A username without a password is not sent, so there is no AUTH to protect.
        $this->assertFalse($this->transportFor('', 25, 'mailer', null)->isAutoTls());
    }

    public function test_tls_still_upgrades_with_starttls(): void
    {
        $this->assertTrue($this->transportFor('tls', 587)->isAutoTls());
    }
}
