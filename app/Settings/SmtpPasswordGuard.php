<?php

namespace App\Settings;

use App\Models\Setting;

/**
 * Admins never see the stored SMTP password. If they could point the mail
 * settings at a server of their own and keep the stored password, Erugo would
 * send it there the next time it sent an email. So changing where mail goes
 * (host, port or encryption) needs the password typed in again.
 */
class SmtpPasswordGuard
{
    public const ADDRESS_KEYS = ['smtp_host', 'smtp_port', 'smtp_encryption'];

    /**
     * $changes is key => submitted value. $passwordGiven is whether a new
     * password (or a request to clear it) came with them.
     */
    public static function needsPassword(array $changes, bool $passwordGiven): bool
    {
        if ($passwordGiven) {
            return false;
        }

        $stored = Setting::whereIn('key', array_merge(self::ADDRESS_KEYS, ['smtp_password']))
            ->pluck('value', 'key');

        if ((string) ($stored['smtp_password'] ?? '') === '') {
            return false;
        }

        foreach (self::ADDRESS_KEYS as $key) {
            if (array_key_exists($key, $changes)
                && (string) $changes[$key] !== (string) ($stored[$key] ?? '')) {
                return true;
            }
        }

        return false;
    }

    public const MESSAGE = 'Enter the SMTP password again to change the mail server, port or encryption.';
}
