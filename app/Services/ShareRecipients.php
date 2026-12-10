<?php

namespace App\Services;

use App\Jobs\sendEmail;
use App\Mail\shareCreatedMail;
use App\Models\Share;
use App\Models\ShareRecipient;
use App\Models\User;
use App\Support\ShareRecipientAccess;
use Illuminate\Support\Facades\Validator;

/**
 * The people a share is sent to: kept with the share, and emailed its link.
 * For a share only they can download, each link carries a token for their
 * own address.
 */
class ShareRecipients
{
    public const MAX = 50;

    /**
     * The usable entries of a "recipients" request field: a valid email (by
     * the same rule the requests are validated with), lower-cased, each
     * address once. Entries without an address are skipped. Callers check
     * the count against MAX.
     *
     * @return array<int, array{email: string, name: string|null}>
     */
    public static function parse($recipients): array
    {
        if (!is_array($recipients)) {
            return [];
        }

        $parsed = [];
        foreach ($recipients as $recipient) {
            if (!is_array($recipient) || !is_string($recipient['email'] ?? null)) {
                continue;
            }
            $email = ShareRecipientAccess::normalize($recipient['email']);
            if (isset($parsed[$email]) || mb_strlen($email) > 255
                || Validator::make(['email' => $email], ['email' => 'email'])->fails()) {
                continue;
            }
            $name = is_string($recipient['name'] ?? null) ? mb_substr(trim($recipient['name']), 0, 255) : null;
            $parsed[$email] = ['email' => $email, 'name' => $name !== '' ? $name : null];
        }

        return array_values($parsed);
    }

    /**
     * Keep the recipients with the share and email each their link. Addresses
     * already on the share are left alone and not emailed again.
     *
     * @param array<int, array{email: string, name: string|null}> $recipients
     */
    public static function addAndNotify(Share $share, User $sender, array $recipients): void
    {
        foreach ($recipients as $recipient) {
            $row = ShareRecipient::firstOrCreate(
                ['share_id' => $share->id, 'email' => $recipient['email']],
                ['name' => $recipient['name']]
            );
            if ($row->wasRecentlyCreated) {
                self::notify($share, $sender, $row);
            }
        }
    }

    private static function notify(Share $share, User $sender, ShareRecipient $recipient): void
    {
        sendEmail::dispatch($recipient->email, shareCreatedMail::class, [
            'user' => $sender,
            'share' => $share,
            // The mail greets by name, so an address without one is greeted by the address.
            'recipient' => ['name' => $recipient->name ?: $recipient->email, 'email' => $recipient->email],
            'accessToken' => $share->isRecipientsOnly() ? ShareRecipientAccess::personalToken($share, $recipient->email) : null,
        ]);
    }
}
