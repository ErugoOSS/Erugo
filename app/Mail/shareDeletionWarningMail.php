<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use App\Models\Share;

class shareDeletionWarningMail extends Mailable
{
    use HasEmailTemplate, Queueable, SerializesModels;

    /**
     * Create a new message instance.
     */
    public $share;
    public $deletion_date;
    public $deletes_in;

    public function __construct(Share $share)
    {
        $this->share = $share;
        $this->deletion_date = $share->expires_at;
        $this->deletes_in = $share->expires_at->diffForHumans();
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
