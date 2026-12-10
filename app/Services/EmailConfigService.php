<?php

namespace App\Services;

use Illuminate\Support\Facades\Mail;
use Illuminate\Mail\Mailable;

class EmailConfigService
{

  private $settingService;
  private $settings;

  public function __construct()
  {
    $this->settingService = new SettingsService();
    $this->settings = $this->settingService->getMailSettings();
  }

  public function configureMailer()
  {
    $settings = $this->settings;

    // Laravel's SMTP transport expects null for no encryption, not an empty
    // string. The settings screen saves "None" as '' and the API accepts 'none'.
    $encryption = $settings['encryption'];
    $noEncryption = $encryption === '' || $encryption === null || strtolower((string) $encryption) === 'none';
    if ($noEncryption) {
      $encryption = null;
    }

    $config = [
      'transport' => 'smtp',
      'host' => $settings['host'],
      'port' => $settings['port'],
      'encryption' => $encryption,
      'timeout' => null,
    ];

    // Only add authentication credentials if they are actually provided
    // This allows SMTP relays that don't require authentication to work
    // Note: We also check for the string "null", which older versions of the
    // settings screen saved for empty fields
    $hasUsername = !empty($settings['username']) && $settings['username'] !== 'null';
    $hasPassword = !empty($settings['password']) && $settings['password'] !== 'null';
    if ($hasUsername && $hasPassword) {
      $config['username'] = $settings['username'];
      $config['password'] = $settings['password'];
    }

    // Set EHLO domain from the sender email address to avoid 'localhost' issues
    // with some SMTP relays (e.g., Gmail SMTP relay)
    if (!empty($settings['from_address']) && strpos($settings['from_address'], '@') !== false) {
      $config['local_domain'] = explode('@', $settings['from_address'])[1];
    }

    // Symfony Mailer switches to STARTTLS whenever the server offers it, so
    // "None" still tried TLS and failed against relays whose certificate PHP
    // can't verify, such as an internal Exchange or Postfix on port 25
    // (issue #129). With "None" and no credentials, send plain SMTP as asked.
    // With credentials, keep upgrading whenever the server offers STARTTLS,
    // as before, so the password isn't sent unencrypted to such servers.
    if ($noEncryption && !($hasUsername && $hasPassword)) {
      $config['auto_tls'] = false;
    }

    $mailer = Mail::build($config);

    return $mailer;
  }

  public function configureMailable(Mailable $mailable)
  {
    $mailable->from($this->settings['from_address'], $this->settings['from_name']);
    return $mailable;
  }
}
