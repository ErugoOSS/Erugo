<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use App\Models\Share;

class shareDownloadedMail extends Mailable
{
    use HasEmailTemplate, Queueable, SerializesModels;
    public $share;
    /**
     * Create a new message instance.
     */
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
