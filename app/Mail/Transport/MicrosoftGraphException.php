<?php

namespace App\Mail\Transport;

use Symfony\Component\Mailer\Exception\TransportException;

/**
 * Sending through Microsoft Graph failed. $reason says why in a word the
 * settings screen can look up (see MicrosoftGraphTransport for the list), and
 * the message says it in English for logs and failed jobs. Neither ever holds
 * the client secret or an access token.
 */
class MicrosoftGraphException extends TransportException
{
    public function __construct(
        string $message,
        public readonly string $reason,
        public readonly ?int $retryAfter = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
