<?php

namespace App\Services;

use Illuminate\Support\Facades\Mail;
use Illuminate\Mail\Mailable;
use App\Support\MailTransport;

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
    if ($this->usesMicrosoftGraph()) {
      return Mail::build([
        'transport' => 'microsoft-graph',
        'tenant_id' => $this->settings['graph_tenant_id'],
        'client_id' => $this->settings['graph_client_id'],
        'client_secret' => $this->settings['graph_client_secret'],
        'sender' => $this->settings['graph_sender'],
      ]);
    }

    $settings = $this->settings;

    // Laravel's SMTP transport expects null for no encryption, not an empty string
    $encryption = $settings['encryption'];
    if ($encryption === '' || $encryption === null) {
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

    $mailer = Mail::build($config);

    return $mailer;
  }

  public function configureMailable(Mailable $mailable)
  {
    // Microsoft 365 sends from the mailbox Erugo signs in to, and Exchange
    // shows that mailbox's own display name whatever name is sent, so the
    // SMTP sender name and address don't apply.
    if ($this->usesMicrosoftGraph()) {
      $mailable->from($this->settings['graph_sender']);
      return $mailable;
    }
    $mailable->from($this->settings['from_address'], $this->settings['from_name']);
    return $mailable;
  }

  public function usesMicrosoftGraph(): bool
  {
    return ($this->settings['transport'] ?? null) === MailTransport::MICROSOFT_GRAPH;
  }
}
