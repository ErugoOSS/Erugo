<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use App\Models\Share;
use App\Models\ShareRecipient;
use App\Models\Setting;

/**
 * The code a recipient types in on the share page to show the address is
 * theirs, for a share only its recipients can download.
 */
class shareAccessCodeMail extends Mailable
{
    use Queueable, SerializesModels;

    public $share;
    public $recipient;
    public $code;
    public $recipient_name;
    public $sender_name;

    public function __construct(Share $share, ShareRecipient $recipient, string $code)
    {
        $this->share = $share;
        $this->recipient = $recipient;
        $this->code = $code;
        $this->recipient_name = $recipient->name ? explode(' ', $recipient->name)[0] : '';
        $this->sender_name = $share->user ? explode(' ', $share->user->name)[0] : '';
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: Setting::where('key', 'email_subject_shareAccessCodeMail.twig')->first()?->value
                ?? 'Your code to download the files',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.shareAccessCodeMail',
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
