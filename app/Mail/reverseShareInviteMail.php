<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use App\Models\User;
use App\Models\ReverseShareInvite;

class reverseShareInviteMail extends Mailable
{
    use HasEmailTemplate, Queueable, SerializesModels;

    /**
     * Create a new message instance.
     */
    public $share;
    public $recipient;
    public $user;
    public $recipient_name;
    public $sender_name;
    public $token;
    public $invite;
    public $isExistingUser;

    public function __construct(User $user, ReverseShareInvite $invite, $token, $isExistingUser = false)
    {
        $this->user = $user;
        $this->invite = $invite;
        $this->token = $token;
        $this->isExistingUser = $isExistingUser;
        $this->recipient_name = explode(' ', $invite->recipient_name)[0];
        $this->sender_name = explode(' ', $user->name)[0];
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
