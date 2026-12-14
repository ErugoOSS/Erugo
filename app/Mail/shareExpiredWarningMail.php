<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use App\Models\Share;

class shareExpiredWarningMail extends Mailable
{
    use HasEmailTemplate, Queueable, SerializesModels;

    /**
     * Create a new message instance.
     */
    public $share;

    public function __construct(Share $share)
    {
        $this->share = $share;
    }

    /**
     * Get the attachments for the message.
     *
     * @return array<int, \Illuminate\Mail\Mailables\Attachment>
     */
    public function attachments(): array
    {
        return [];
    }
}
