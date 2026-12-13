<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The mail the "Send test email" button sends, to check the mail settings.
 * It has no template of its own, so it works even if the email templates
 * have been edited into something broken.
 */
class mailSettingsTestMail extends Mailable
{
    public function __construct(
        public string $applicationName,
        public string $transportLabel,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->applicationName . ': test email');
    }

    public function content(): Content
    {
        $name = e($this->applicationName);
        $transport = e($this->transportLabel);

        return new Content(htmlString: <<<HTML
            <p>This is a test email from {$name}.</p>
            <p>It was sent with {$transport}, so the mail settings work.</p>
            HTML);
    }
}
