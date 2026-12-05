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
 * certificate PHP couldn't verify.
 */
class SmtpNoEncryptionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function transportFor(?string $encryption, int $port = 25): EsmtpTransport
    {
        foreach (['smtp_host' => 'relay.example.com', 'smtp_port' => (string) $port, 'smtp_encryption' => $encryption] as $key => $value) {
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

    public function test_tls_still_upgrades_with_starttls(): void
    {
        $this->assertTrue($this->transportFor('tls', 587)->isAutoTls());
    }
}
